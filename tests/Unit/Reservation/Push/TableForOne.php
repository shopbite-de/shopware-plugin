<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation\Push;

use Doctrine\DBAL\DriverManager;
use Psr\Log\AbstractLogger;
use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\BusinessHourEntity;
use ShopBite\Holiday\HolidayCollection;
use ShopBite\Reservation\BookWork;
use ShopBite\Reservation\DeferredEvents;
use ShopBite\Reservation\Guest\GuestCode;
use ShopBite\Reservation\Guest\GuestDesk;
use ShopBite\Reservation\Guest\GuestKey;
use ShopBite\Reservation\Guest\GuestLimits;
use ShopBite\Reservation\Push\GuestDevices;
use ShopBite\Reservation\Push\GuestMessages;
use ShopBite\Reservation\Push\PushKeys;
use ShopBite\Reservation\Push\PushMessageDue;
use ShopBite\Reservation\Push\PushMessageHandler;
use ShopBite\Reservation\Push\PushRounds;
use ShopBite\Reservation\Push\PushSender;
use ShopBite\Reservation\Push\PushService;
use ShopBite\Reservation\Push\PushStore;
use ShopBite\Reservation\ReservationBook;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationStore;
use ShopBite\Reservation\RestaurantCalendar;
use ShopBite\Reservation\Step;
use ShopBite\Reservation\StepRequest;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateCollection;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * A restaurant with one table, one reservation in the state `requested`, and everything between a tap
 * of the staff and the phone of the guest as it runs in a shop: the book, the desk, the queue, the
 * scheduled task, the worker. Only the database (SQLite in memory), the clock, the state machine of
 * Shopware and the push service are others.
 */
final class TableForOne implements MessageBusInterface
{
    public const string CHANNEL = '0190000000007000800000000000b001';
    public const string ID = '0190000000007000800000000000c001';
    public const string CUSTOMER = '0190000000007000800000000000f001';
    private const string TABLE = '0190000000007000800000000000d001';
    private const string ROOM = '0190000000007000800000000000e001';
    private const int ROUND = 300;

    public SqliteConnection $connection;
    public MockClock $clock;
    public Phone $phone;
    public GuestDevices $devices;
    public GuestDesk $desk;
    public PushStore $store;
    public PushRounds $rounds;
    public PushMessageHandler $worker;
    /** @var list<array{string, \DateTimeImmutable}> message, from when on */
    public array $queue = [];
    /** @var list<array<string, string>> what the phone got, with the moment as `at` */
    public array $got = [];
    /** @var list<array{state: string, startsAt: string, cancelledBy: ?string}> the reservation when the phone got it, for who wants to know */
    public array $seen = [];
    /** @var list<array<string, string>> what other devices of the guest got */
    public array $gotByOthers = [];
    /** @var array<string, int> kind and language => bytes of the whole body, also of a message that was not accepted */
    public array $lengths = [];
    /** @var array<string, Phone> */
    private array $others = [];
    /** @var list<int> how many messages the phone had when the guest cancelled */
    public array $guestCancelledAfter = [];
    /** @var list<string> level, message and context */
    public array $log = [];
    public bool $isWorkerRunning = true;
    public bool $isQueueThere = true;
    public bool $isPhoneOff = false;
    /** @var array<string, array{int, array<string, mixed>}> what the push service keeps for a phone that is off: topic => until when, message */
    private array $kept = [];
    /** @var list<string> messages the queue has heard of before the commit */
    public array $early = [];
    /** @var \Closure(): MockResponse */
    public \Closure $pushService;
    /** @var array<string, int> limit => how often it was asked */
    public array $limits = [];

    private readonly ReservationBook $book;
    private readonly GuestKey $guest;
    private readonly \DateTimeZone $zone;
    private int $lastRound = 0;

    /**
     * @param \Closure(class-string): object $stub
     */
    public function __construct(\Closure $stub, string $startsAt = '2027-01-09 19:00', string $now = '2027-01-05 12:00', bool $isSubscribed = true)
    {
        $this->zone = new \DateTimeZone('Europe/Berlin');
        $this->clock = new MockClock(new \DateTimeImmutable($now, $this->zone));
        $this->pushService = static fn (): MockResponse => new MockResponse('', ['http_code' => 201]);
        $this->phone = new Phone();
        $this->guest = GuestKey::code(new GuestCode('secret')->of(self::ID));
        $this->createDatabase($startsAt);

        $store = new ReservationStore($this->connection);
        $calendar = new RestaurantCalendar($this->connection, $this->found($stub, self::hours()), $this->found($stub, new HolidayCollection()));
        $stateMachine = $stub(StateMachineRegistry::class);
        $stateMachine->method('transition')->willReturnCallback(function (Transition $transition): StateMachineStateCollection {
            $this->connection->executeStatement('UPDATE shopbite_reservation SET state_id = :state', ['state' => [
                'confirm' => 'confirmed', 'decline' => 'declined', 'cancel' => 'cancelled', 'restore' => 'confirmed', 'seat' => 'seated', 'no_show' => 'no_show',
            ][$transition->getTransitionName()]]);

            return new StateMachineStateCollection();
        });
        $limiter = $stub(RateLimiter::class);
        $limiter->method('ensureAccepted')->willReturnCallback(function (string $limit): void {
            $this->limits[$limit] = ($this->limits[$limit] ?? 0) + 1;
        });
        $logger = new class ($this->log) extends AbstractLogger {
            /** @param list<string> $log */
            public function __construct(private array &$log)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->log[] = $level . ' ' . $message . ' ' . json_encode($context);
            }
        };
        $limits = new GuestLimits($limiter);
        $work = new BookWork($store, $stateMachine, new DeferredEvents(new EventDispatcher()));
        $keys = new PushKeys('secret');
        $this->store = new PushStore($this->connection);
        $messages = new GuestMessages($this->store, $this, $logger);
        $this->desk = new GuestDesk($store, $calendar, $work, new GuestCode('secret'), $limits, $this->clock);
        $this->devices = new GuestDevices($store, $calendar, $this->desk, $limits, $this->store, $keys, $messages, $this->clock);
        $this->book = new ReservationBook($store, $calendar, $work, $messages, $this->store, $this->clock);
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $response = ($this->pushService)();
            $sent = json_decode(($this->others[$url] ?? $this->phone)->read($options['body']), true);
            $this->lengths[$sent['kind'] . ' ' . $sent['language']] = \strlen($options['body']);
            if ($response->getInfo('http_code') === 201 && isset($this->others[$url])) {
                $this->gotByOthers[] = json_decode($this->others[$url]->read($options['body']), true);
            } elseif ($response->getInfo('http_code') === 201) {
                $message = json_decode($this->phone->read($options['body']), true);
                $header = static fn (string $name): string => substr($options['normalized_headers'][$name][0], \strlen($name) + 2);
                if ($this->isPhoneOff) {
                    // RFC 8030: one with the same topic replaces the one that waits, with its time to live.
                    unset($this->kept[$header('topic')]);
                    $this->kept[$header('topic')] = [$this->clock->now()->getTimestamp() + (int) $header('ttl'), $message];
                } else {
                    $this->got[] = ['at' => $this->local('Y-m-d H:i'), ...$message];
                }
            }

            return $response;
        });
        $this->worker = new PushMessageHandler(new PushSender($this->store, $store, $calendar, $keys, new PushService($client, $this->clock), $messages, $logger, $this->clock));
        $this->rounds = new PushRounds($this->store, $store, $messages, $this->clock);
        $this->lastRound = $this->clock->now()->getTimestamp();
        if ($isSubscribed) {
            $this->subscribe();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function subscribe(?Phone $phone = null, string $language = 'de'): array
    {
        if ($phone !== null) {
            $this->others[$phone->endpoint] = $phone;
        }

        return $this->devices->subscribe(self::CHANNEL, $this->guest, ($phone ?? $this->phone)->device(new PushKeys('secret')->of(self::CHANNEL)->public, $language), null);
    }

    /**
     * @return array<string, mixed>
     */
    public function unsubscribe(): array
    {
        return $this->devices->unsubscribe(self::CHANNEL, $this->guest, $this->phone->endpoint);
    }

    public function isSubscribed(): bool
    {
        return $this->devices->status(self::CHANNEL, $this->guest, $this->phone->endpoint)['subscribed'] === true;
    }

    /**
     * @return bool whether it was open to them
     */
    public function cancelAsGuest(): bool
    {
        $before = $this->stored()['state'];

        try {
            $this->desk->cancel(self::CHANNEL, new GuestCode('secret')->of(self::ID), Context::createDefaultContext());
        } catch (ReservationRefused) {
            return false;
        }

        if ($before === $this->stored()['state']) {
            return false;
        }
        $this->guestCancelledAfter[] = \count($this->got);

        return true;
    }

    /**
     * Shopware's own route for states, past the book.
     */
    public function administratorSets(string $state): void
    {
        $this->connection->executeStatement('UPDATE shopbite_reservation SET state_id = :state', ['state' => $state]);
        $this->work();
    }

    /**
     * @param array<string, mixed> $details
     *
     * @return bool whether the book has taken it
     */
    public function staff(Step $step, ?string $startsAt = null, array $details = []): bool
    {
        $revision = (int) $this->connection->fetchOne('SELECT revision FROM shopbite_reservation');

        try {
            $this->book->step(self::CHANNEL, $this->zone, self::ID, new StepRequest($step, $revision, $startsAt === null ? null : new \DateTimeImmutable($startsAt, $this->zone), null, $details), Context::createDefaultContext());
        } catch (ReservationRefused) {
            return false;
        } finally {
            $this->work();
        }

        return true;
    }

    /**
     * @param array<string, mixed> $body
     */
    public function set(array $body): void
    {
        $this->book->changeSettings(self::CHANNEL, $this->zone, $body);
    }

    /**
     * Time goes by, with the scheduled task every five minutes and the queue while the worker runs.
     */
    public function until(string $moment): void
    {
        $end = new \DateTimeImmutable($moment, $this->zone);
        while ($this->clock->now() < $end) {
            $this->clock->sleep(min($this->queue === [] ? self::ROUND : 60, $end->getTimestamp() - $this->clock->now()->getTimestamp()));
            $this->work();
        }
    }

    public function switchPhoneOn(): void
    {
        $this->isPhoneOff = false;
        foreach ($this->kept as [$until, $message]) {
            if ($this->clock->now()->getTimestamp() < $until) {
                $this->got[] = ['at' => $this->local('Y-m-d H:i'), ...$message];
            }
        }
        $this->kept = [];
    }

    public function stopWorker(): void
    {
        $this->isWorkerRunning = false;
    }

    public function startWorker(): void
    {
        $this->isWorkerRunning = true;
        $this->work();
    }

    public function work(): void
    {
        if (!$this->isWorkerRunning) {
            return;
        }
        if ($this->clock->now()->getTimestamp() - $this->lastRound >= self::ROUND) {
            $this->lastRound = $this->clock->now()->getTimestamp();
            $this->rounds->run();
        }
        for ($turn = 0; $turn < 10; ++$turn) {
            $ready = array_filter($this->queue, fn (array $entry): bool => $entry[1] <= $this->clock->now());
            $this->queue = array_values(array_diff_key($this->queue, $ready));
            foreach ($ready as [$id]) {
                ($this->worker)(new PushMessageDue($id));
            }
        }
    }

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        if (!$this->isQueueThere) {
            throw new \RuntimeException('The queue is gone. https://fcm.googleapis.com/secret');
        }
        \assert($message instanceof PushMessageDue);
        if ($this->connection->isTransactionActive()) {
            $this->early[] = $message->id;
        }
        $delay = array_sum(array_map(static fn (object $stamp): int => $stamp instanceof DelayStamp ? $stamp->getDelay() : 0, $stamps));
        $this->queue[] = [$message->id, $this->clock->now()->modify('+' . $delay . ' milliseconds')];

        return new Envelope($message, $stamps);
    }

    /**
     * @return list<string> e.g. "2027-01-05 12:00 confirmed for 2027-01-09 19:00"
     */
    public function heard(): array
    {
        return array_map(static fn (array $message): string => \sprintf('%s %s for %s %s', $message['at'], $message['kind'], $message['date'], $message['time']), $this->got);
    }

    /**
     * @return array{state: string, startsAt: string, cancelledBy: ?string}
     */
    public function stored(): array
    {
        $row = $this->connection->fetchAssociative('SELECT state_id, starts_at, cancelled_by FROM shopbite_reservation');
        \assert($row !== false);

        return ['state' => $row['state_id'], 'startsAt' => new \DateTimeImmutable($row['starts_at'], new \DateTimeZone('UTC'))->setTimezone($this->zone)->format('Y-m-d H:i'), 'cancelledBy' => $row['cancelled_by']];
    }

    public function count(string $table): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM shopbite_reservation_push_' . $table);
    }

    public function local(string $format): string
    {
        return $this->clock->now()->setTimezone($this->zone)->format($format);
    }

    private function createDatabase(string $startsAt): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => SqliteConnection::class]);
        \assert($connection instanceof SqliteConnection);
        $this->connection = $connection;
        $sqlite = $connection->getNativeConnection();
        \assert($sqlite instanceof \PDO);
        $sqlite->sqliteCreateFunction('LEAST', static fn (string ...$values): string => min($values));
        $sqlite->sqliteCreateFunction('CONCAT', static fn (?string ...$values): string => implode('', $values));
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        foreach ([
            'sales_channel (id, business_time_zone)',
            'sales_channel_domain (sales_channel_id, url, created_at)',
            'scheduled_task (id, name UNIQUE, scheduled_task_class, run_interval, default_run_interval, status, next_execution_time, created_at)',
            'shopbite_reservation_settings (sales_channel_id PRIMARY KEY, mode, durations, delete_after_days, tables_revision, last_deletion_at, guest_push INTEGER, minimum_notice_minutes, days_ahead, last_arrival_minutes, largest_online_group, hold_minutes, created_at, updated_at)',
            'shopbite_reservation (id PRIMARY KEY, sales_channel_id, customer_id, state_id, revision, last_step, day, starts_at, ends_at, freed_at, cancelled_at, cancelled_by, hold_until, is_online, people, name, phone, note, created_at, updated_at)',
            'state_machine_state (id, state_machine_id, technical_name)',
            'state_machine_history (id, referenced_id, referenced_version_id, state_machine_id, entity_name, from_state_id, to_state_id, action_name, user_id, integration_id, created_at)',
            '`user` (id, username, first_name, last_name)',
            'shopbite_reservation_table_assignment (reservation_id, table_id)',
            'shopbite_reservation_table (id, room_id, name, min_people, max_people, position, active)',
            'shopbite_reservation_room (id, sales_channel_id, name, position, active)',
            'shopbite_reservation_push_subscription (id PRIMARY KEY, reservation_id REFERENCES shopbite_reservation (id) ON DELETE CASCADE, endpoint_hash, endpoint, p256dh, auth, language, key_fingerprint, created_at, updated_at, UNIQUE (reservation_id, endpoint_hash))',
            'shopbite_reservation_push_message (id PRIMARY KEY, subscription_id REFERENCES shopbite_reservation_push_subscription (id) ON DELETE CASCADE, kind, occasion INTEGER, starts_at, due_at, valid_until, claimed_at, attempts INTEGER, created_at, UNIQUE (subscription_id, kind, occasion))',
        ] as $table) {
            $connection->executeStatement('CREATE TABLE ' . $table);
        }
        foreach (['requested', 'confirmed', 'declined', 'cancelled', 'expired', 'seated', 'no_show'] as $state) {
            $connection->insert('state_machine_state', ['id' => $state, 'technical_name' => $state]);
        }
        $start = new \DateTimeImmutable($startsAt, $this->zone);
        $utc = static fn (\DateTimeImmutable $moment): string => $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        $connection->insert('sales_channel', ['id' => hex2bin(self::CHANNEL), 'business_time_zone' => 'Europe/Berlin']);
        $connection->insert('shopbite_reservation_settings', [
            'sales_channel_id' => hex2bin(self::CHANNEL), 'mode' => 'online', 'durations' => '[{"upToPeople":null,"minutes":120}]', 'delete_after_days' => 30, 'tables_revision' => 1,
            'guest_push' => 1, 'minimum_notice_minutes' => 120, 'days_ahead' => 60, 'last_arrival_minutes' => 60, 'largest_online_group' => 9, 'hold_minutes' => 120, 'created_at' => $utc($this->clock->now()),
        ]);
        $connection->insert('shopbite_reservation', [
            'id' => hex2bin(self::ID), 'sales_channel_id' => hex2bin(self::CHANNEL), 'customer_id' => hex2bin(self::CUSTOMER), 'state_id' => 'requested', 'revision' => 1, 'day' => $start->format('Y-m-d'),
            'starts_at' => $utc($start), 'ends_at' => $utc($start->modify('+2 hours')), 'hold_until' => $utc($this->clock->now()->modify('+2 hours')), 'is_online' => 1, 'people' => 2,
            'name' => 'Anna Muster', 'phone' => '030 1234567', 'created_at' => $utc($this->clock->now()),
        ]);
        $connection->insert('shopbite_reservation_room', ['id' => hex2bin(self::ROOM), 'sales_channel_id' => hex2bin(self::CHANNEL), 'name' => 'R', 'position' => 0, 'active' => 1]);
        $connection->insert('shopbite_reservation_table', ['id' => hex2bin(self::TABLE), 'room_id' => hex2bin(self::ROOM), 'name' => 'T1', 'min_people' => 1, 'max_people' => 4, 'position' => 0, 'active' => 1]);
        $connection->insert('shopbite_reservation_table_assignment', ['reservation_id' => hex2bin(self::ID), 'table_id' => hex2bin(self::TABLE)]);
    }

    private static function hours(): BusinessHourCollection
    {
        $hours = new BusinessHourCollection();
        for ($day = 1; $day <= 7; ++$day) {
            $hour = new BusinessHourEntity();
            $hour->setUniqueIdentifier('day' . $day);
            $hour->assign(['dayOfWeek' => $day, 'openingTime' => '11:00', 'closingTime' => '23:00']);
            $hours->add($hour);
        }

        return $hours;
    }

    /**
     * @param \Closure(class-string): object $stub
     */
    private function found(\Closure $stub, BusinessHourCollection|HolidayCollection $collection): EntityRepository
    {
        $repository = $stub(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult($collection->first()?->getApiAlias() ?? 'entity', 0, $collection, null, new Criteria(), Context::createDefaultContext()));

        return $repository;
    }
}
