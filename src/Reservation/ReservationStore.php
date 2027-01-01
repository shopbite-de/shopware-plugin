<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;

use function Psl\Type\bool;
use function Psl\Type\int;
use function Psl\Type\nullable;
use function Psl\Type\string;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The tables of the reservation book in plain SQL. Every read leaves out what is past its deletion
 * period (`$keptSince`), whether the task has run or not.
 *
 * Not under a transaction of the caller: locked() has to begin its own.
 */
final readonly class ReservationStore
{
    /** How long a request waits for the book of its restaurant before it is refused as BUSY. */
    private const int LOCK_WAIT_SECONDS = 5;

    /** MariaDB and MySQL, after a deadlock has ended the transaction with its savepoints. */
    private const int NO_SUCH_SAVEPOINT = 1305;

    /**
     * MariaDB from 11.6.2: a row has changed since this transaction began to read. Somebody wrote it
     * without the lock of the book, as the deletion of a customer does (`customer_id`).
     */
    private const int ROW_HAS_CHANGED = 1020;

    /**
     * When a reservation counts as ended for its deletion: a cancelled or declined one at
     * `cancelled_at`, a request nobody answered with its hold time, every other one with its visit.
     *
     * Here and in every other read `cancelled_at`, `cancelled_by`, `freed_at` and `hold_until` count
     * only in the state they belong to (the table: ReservationStoreTest::states()). Shopware's own
     * state route leaves them there when an administrator confirms, restores or takes back.
     */
    private const string ENDED = 'LEAST(r.ends_at, COALESCE(CASE WHEN ' . self::CALLED_OFF . ' THEN r.cancelled_at WHEN ' . self::WAITING . ' THEN r.hold_until END, r.ends_at))';

    private const string CALLED_OFF = "s.technical_name IN ('" . ReservationStates::CANCELLED . "', '" . ReservationStates::DECLINED . "')";

    private const string WAITING = "s.technical_name IN ('" . ReservationStates::REQUESTED . "', '" . ReservationStates::EXPIRED . "')";

    /** What the staff can still answer. */
    private const string UNANSWERED = self::WAITING . ' AND r.hold_until IS NOT NULL AND r.starts_at > :now';

    /** What its guest can still cancel, and a visit that goes on: GuestDesk::listed(). */
    private const string UPCOMING = "((s.technical_name IN ('" . ReservationStates::REQUESTED . "', '" . ReservationStates::EXPIRED . "', '" . ReservationStates::CONFIRMED . "') AND r.starts_at > :now)"
        . " OR (r.ends_at > :now AND (s.technical_name = '" . ReservationStates::CONFIRMED . "' OR (s.technical_name = '" . ReservationStates::SEATED . "' AND r.freed_at IS NULL))))";

    /** The states that take tables, a request only while its hold time runs. */
    private const string TAKES_TABLES = 's.technical_name IN (:blocking) AND (s.technical_name <> :requested OR r.hold_until > :now)';

    /** Until when a reservation takes its tables. */
    private const string TAKEN_UNTIL = "LEAST(r.ends_at, COALESCE(CASE WHEN s.technical_name = '" . ReservationStates::SEATED . "' THEN r.freed_at END, r.ends_at))";

    private const string OF_CUSTOMER = 'FROM shopbite_reservation r INNER JOIN state_machine_state s ON s.id = r.state_id
             WHERE r.customer_id = :customer AND r.sales_channel_id = :channel AND ' . self::ENDED . ' >= :keptSince';

    private const array IDS = ['ids' => ArrayParameterType::BINARY, 'blocking' => ArrayParameterType::STRING];

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private Connection $connection)
    {
    }

    public static function moment(mixed $stored): ?\DateTimeImmutable
    {
        return \is_string($stored) ? new \DateTimeImmutable($stored, new \DateTimeZone('UTC')) : null;
    }

    /**
     * Runs one piece of work while no other request changes this restaurant's book, in one
     * transaction. The lock is the restaurant's settings row, taken by the first statement: what
     * is read afterwards is what the request before it has committed. Other restaurants and orders
     * do not wait (they never touch this row; the sales channel's row must not be locked, because
     * every order refers to it).
     *
     * Nothing slow and no event belongs in here. A request that waits too long or loses a deadlock
     * is refused, not tried again: whoever sent it sends it again (attemptId, revision). Shopware's
     * RetryableTransaction is no help: it would wait ten more times, and its way without retries
     * does not exist in 6.7.3.
     *
     * @template T
     *
     * @param callable(ReservationSettings): T $work
     * @param \DateTimeImmutable|null          $createdAt makes the row when there is none yet
     *
     * @return T
     */
    public function locked(string $salesChannelId, callable $work, ?\DateTimeImmutable $createdAt = null): mixed
    {
        $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_WAIT_SECONDS);

        try {
            return $this->connection->transactional(function () use ($salesChannelId, $work, $createdAt): mixed {
                if ($createdAt !== null) {
                    $this->createSettings($salesChannelId, $createdAt);
                }

                return $work(ReservationSettings::fromRow($this->connection->fetchAssociative(
                    'SELECT * FROM shopbite_reservation_settings WHERE sales_channel_id = :channel FOR UPDATE',
                    ['channel' => Uuid::fromHexToBytes($salesChannelId)],
                )));
            });
        } catch (\Throwable $exception) {
            if ($this->connection->getTransactionNestingLevel() > 0) {
                // A deadlock in a nested transaction (Shopware's writes) ends the whole one in the
                // database. DBAL then fails to go back to the savepoint and still believes in a
                // transaction (doctrine/dbal#6651). A new connection is in none.
                $this->connection->close();
            }

            throw self::isLostLock($exception) ? new ReservationRefused(ReservationRefused::BUSY) : $exception;
        } finally {
            $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    public function settings(string $salesChannelId): ReservationSettings
    {
        return ReservationSettings::fromRow($this->connection->fetchAssociative(
            'SELECT * FROM shopbite_reservation_settings WHERE sales_channel_id = :channel',
            ['channel' => Uuid::fromHexToBytes($salesChannelId)],
        ));
    }

    private static function isLostLock(\Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RetryableException || ($cause instanceof DriverException && \in_array($cause->getCode(), [self::NO_SUCH_SAVEPOINT, self::ROW_HAS_CHANGED], true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Makes sure there is a row to lock.
     */
    private function createSettings(string $salesChannelId, \DateTimeImmutable $now): void
    {
        $default = new ReservationSettings();
        $this->connection->executeStatement(
            'INSERT INTO shopbite_reservation_settings (sales_channel_id, mode, durations, delete_after_days, created_at)
             VALUES (:channel, :mode, :durations, :days, :now)
             ON DUPLICATE KEY UPDATE sales_channel_id = sales_channel_id',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'now' => self::stored($now), ...self::settingValues($default)],
        );
    }

    public function writeSettings(string $salesChannelId, ReservationSettings $settings, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE shopbite_reservation_settings
             SET mode = :mode, durations = :durations, delete_after_days = :days, guest_push = :push' . self::assignments($settings->onlineColumns()) . ', updated_at = :now
             WHERE sales_channel_id = :channel',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'now' => self::stored($now), 'push' => (int) $settings->isPushSet(), ...self::settingValues($settings), ...$settings->onlineColumns()],
        );
    }

    /**
     * @param ?string $customerId only when it is theirs; null = whosever it is
     */
    public function find(string $salesChannelId, string $id, \DateTimeImmutable $keptSince, \DateTimeImmutable $now, ?string $customerId = null): ?Reservation
    {
        return $this->reservations($salesChannelId, 'r.sales_channel_id = :channel AND r.id = :id' . ($customerId === null ? '' : ' AND r.customer_id = :customer'), [
            'channel' => Uuid::fromHexToBytes($salesChannelId),
            'id' => Uuid::fromHexToBytes($id),
            ...($customerId === null ? [] : ['customer' => Uuid::fromHexToBytes($customerId)]),
        ], $keptSince, $now)[0] ?? null;
    }

    /**
     * @return list<Reservation> what is to come first, the next one at the top, then the others, the latest visit at the top
     */
    public function ofCustomer(string $salesChannelId, string $customerId, int $limit, int $offset, \DateTimeImmutable $keptSince, \DateTimeImmutable $now): array
    {
        /** @var list<string> $ids binary */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT r.id ' . self::OF_CUSTOMER . '
             ORDER BY ' . self::UPCOMING . ' DESC, CASE WHEN ' . self::UPCOMING . ' THEN r.starts_at END, r.starts_at DESC, r.id
             LIMIT ' . $limit . ' OFFSET ' . $offset,
            self::ofCustomerParameters($salesChannelId, $customerId, $keptSince, $now),
        );

        return $this->inOrder($salesChannelId, $ids, $keptSince, $now);
    }

    /**
     * @return array{total: int, upcoming: int}
     */
    public function countOfCustomer(string $salesChannelId, string $customerId, \DateTimeImmutable $keptSince, \DateTimeImmutable $now): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS total, COUNT(CASE WHEN ' . self::UPCOMING . ' THEN 1 END) AS upcoming ' . self::OF_CUSTOMER,
            self::ofCustomerParameters($salesChannelId, $customerId, $keptSince, $now),
        );

        return ['total' => int()->coerce($row['total'] ?? 0), 'upcoming' => int()->coerce($row['upcoming'] ?? 0)];
    }

    /**
     * @return array<string, string>
     */
    private static function ofCustomerParameters(string $salesChannelId, string $customerId, \DateTimeImmutable $keptSince, \DateTimeImmutable $now): array
    {
        return [
            'customer' => Uuid::fromHexToBytes($customerId),
            'channel' => Uuid::fromHexToBytes($salesChannelId),
            'keptSince' => self::stored($keptSince),
            'now' => self::stored($now),
        ];
    }

    /**
     * Keeps the account from being deleted until the transaction ends. Only inside locked(), so while
     * something else holds the row of the customer, the whole book of the restaurant waits, at most
     * LOCK_WAIT_SECONDS.
     *
     * @return ?string null when it is deleted already
     */
    public function lockCustomer(string $customerId): ?string
    {
        return $this->connection->fetchOne('SELECT 1 FROM customer WHERE id = :customer LOCK IN SHARE MODE', ['customer' => Uuid::fromHexToBytes($customerId)]) === false ? null : $customerId;
    }

    public function idOfAttempt(string $salesChannelId, string $attemptId): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(id)) FROM shopbite_reservation WHERE sales_channel_id = :channel AND attempt_id = :attempt',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'attempt' => $attemptId],
        );

        return \is_string($id) ? $id : null;
    }

    /**
     * @return list<Reservation> by start
     */
    public function ofDays(string $salesChannelId, string $from, string $until, \DateTimeImmutable $keptSince, \DateTimeImmutable $now): array
    {
        return $this->reservations($salesChannelId, 'r.sales_channel_id = :channel AND r.day BETWEEN :from AND :until', [
            'channel' => Uuid::fromHexToBytes($salesChannelId),
            'from' => $from,
            'until' => $until,
        ], $keptSince, $now);
    }

    /**
     * What guests have asked for and the staff can still answer: first the requests, the one whose
     * hold time ends next at the top, then those that expired, the next visit at the top. There are
     * at most GuestDesk::MAX_OPEN requests, so the limit never cuts one off.
     *
     * @return list<Reservation>
     */
    public function unanswered(string $salesChannelId, int $limit, \DateTimeImmutable $keptSince, \DateTimeImmutable $now): array
    {
        /** @var list<string> $ids binary */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT r.id FROM shopbite_reservation r INNER JOIN state_machine_state s ON s.id = r.state_id
             WHERE r.sales_channel_id = :channel AND ' . self::UNANSWERED . ' AND ' . self::ENDED . ' >= :keptSince
             ORDER BY (s.technical_name = :requested AND r.hold_until > :now) DESC,
                CASE WHEN s.technical_name = :requested AND r.hold_until > :now THEN r.hold_until ELSE r.starts_at END, r.starts_at, r.id
             LIMIT ' . $limit,
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'now' => self::stored($now), 'keptSince' => self::stored($keptSince), 'requested' => ReservationStates::REQUESTED],
        );

        return $this->inOrder($salesChannelId, $ids, $keptSince, $now);
    }

    /**
     * @param list<string> $ids binary
     *
     * @return list<Reservation> in the order of the ids, without those that are gone meanwhile
     */
    private function inOrder(string $salesChannelId, array $ids, \DateTimeImmutable $keptSince, \DateTimeImmutable $now): array
    {
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach ($this->reservations($salesChannelId, 'r.id IN (:ids)', ['ids' => $ids], $keptSince, $now) as $reservation) {
            $found[$reservation->id] = $reservation;
        }

        return array_values(array_filter(array_map(static fn (string $id): ?Reservation => $found[Uuid::fromBytesToHex($id)] ?? null, $ids)));
    }

    /**
     * How many requests wait for an answer while their hold time runs.
     */
    public function countRequests(string $salesChannelId, \DateTimeImmutable $now): int
    {
        return int()->coerce($this->connection->fetchOne(
            'SELECT COUNT(*) FROM shopbite_reservation r INNER JOIN state_machine_state s ON s.id = r.state_id
             WHERE r.sales_channel_id = :channel AND r.hold_until > :now AND s.technical_name = :requested',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'now' => self::stored($now), 'requested' => ReservationStates::REQUESTED],
        ));
    }

    /**
     * The telephone numbers of everything in unanswered(), without its limit.
     *
     * @return array<string, string> id => number in one writing
     */
    private function unansweredPhones(string $salesChannelId, \DateTimeImmutable $keptSince, \DateTimeImmutable $now): array
    {
        /** @var array<string, ?string> $phones */
        $phones = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(r.id)), r.phone FROM shopbite_reservation r INNER JOIN state_machine_state s ON s.id = r.state_id
             WHERE r.sales_channel_id = :channel AND ' . self::UNANSWERED . ' AND ' . self::ENDED . ' >= :keptSince',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'now' => self::stored($now), 'keptSince' => self::stored($keptSince)],
        );

        return array_map(static fn (?string $phone): string => Entry::normalPhone((string) $phone), $phones);
    }

    /**
     * Requests whose hold time is over and that are still stored as requested.
     *
     * @return list<string>
     */
    public function idsToExpire(string $salesChannelId, \DateTimeImmutable $now, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(r.id)) FROM shopbite_reservation r INNER JOIN state_machine_state s ON s.id = r.state_id
             WHERE r.sales_channel_id = :channel AND r.hold_until <= :now AND s.technical_name = :requested
             ORDER BY r.hold_until LIMIT ' . $limit,
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'now' => self::stored($now), 'requested' => ReservationStates::REQUESTED],
        );

        return $ids;
    }

    /**
     * @return list<DiningTable> in the order of the restaurant, also those that are switched off
     */
    public function tables(string $salesChannelId): array
    {
        return array_map(self::table(...), $this->connection->fetchAllAssociative(
            'SELECT ' . self::tableColumns() . '
             FROM shopbite_reservation_table t
             INNER JOIN shopbite_reservation_room room ON room.id = t.room_id
             WHERE room.sales_channel_id = :channel
             ORDER BY room.position, t.position, t.id',
            ['channel' => Uuid::fromHexToBytes($salesChannelId)],
        ));
    }

    /**
     * Every use of a table that can matter for a visit in [from, to), by start. Which of them do,
     * says TableUse.
     *
     * @return list<TableUse>
     */
    public function tableUses(string $salesChannelId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $exceptId, \DateTimeImmutable $now): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(a.table_id)) AS table_id, LOWER(HEX(r.id)) AS reservation_id, s.technical_name AS state, r.starts_at, r.ends_at, r.freed_at
             FROM shopbite_reservation r
             INNER JOIN state_machine_state s ON s.id = r.state_id
             INNER JOIN shopbite_reservation_table_assignment a ON a.reservation_id = r.id
             WHERE r.sales_channel_id = :channel AND r.id <> :except AND ' . self::TAKES_TABLES . '
               AND r.starts_at > :earliest AND (r.starts_at < :to OR s.technical_name = :seated)
             ORDER BY r.starts_at, r.id',
            [
                'channel' => Uuid::fromHexToBytes($salesChannelId),
                'except' => $exceptId === null ? '' : Uuid::fromHexToBytes($exceptId),
                'blocking' => ReservationStates::BLOCKING,
                'seated' => ReservationStates::SEATED,
                'requested' => ReservationStates::REQUESTED,
                'now' => self::stored($now),
                'to' => self::stored($to),
                // No visit is longer: keeps the search to the index range around the moment.
                'earliest' => self::stored($from->setTimestamp($from->getTimestamp() - 60 * ReservationSettings::MAX_MINUTES - 3600 * TableUse::OVERSTAY_HOURS)),
            ],
            self::IDS,
        );

        return array_map(static fn (array $row): TableUse => new TableUse(
            string()->coerce($row['table_id']),
            string()->coerce($row['reservation_id']),
            $row['state'] === ReservationStates::SEATED,
            self::required($row['starts_at']),
            self::required($row['ends_at']),
            self::freedAt($row),
            $row['state'] === ReservationStates::REQUESTED,
        ), $rows);
    }

    /**
     * @param \DateTimeImmutable|null $holdUntil null = confirmed, else a request of a guest that holds its table until then
     * @param ?string                 $customerId who was logged in, from lockCustomer(); entries of the staff have none
     */
    public function insert(string $salesChannelId, string $id, Entry $entry, string $day, \DateTimeImmutable $endsAt, \DateTimeImmutable $now, ?\DateTimeImmutable $holdUntil = null, ?string $customerId = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO shopbite_reservation
                (id, sales_channel_id, state_id, attempt_id, revision, day, starts_at, ends_at, people, name, phone, note, is_online, hold_until, created_at' . ($customerId === null ? '' : ', customer_id') . ')
             SELECT :id, :channel, s.id, :attempt, 1, :day, :startsAt, :endsAt, :people, :name, :phone, :note, :isOnline, :holdUntil, :now' . ($customerId === null ? '' : ', :customer') . '
             FROM state_machine_state s
             INNER JOIN state_machine m ON m.id = s.state_machine_id
             WHERE m.technical_name = :machine AND s.technical_name = :state',
            [
                'id' => Uuid::fromHexToBytes($id),
                'channel' => Uuid::fromHexToBytes($salesChannelId),
                'attempt' => $entry->attemptId,
                'day' => $day,
                'startsAt' => self::stored($entry->startsAt),
                'endsAt' => self::stored($endsAt),
                'people' => $entry->people,
                'name' => $entry->name,
                'phone' => $entry->phone,
                'note' => $entry->note,
                'isOnline' => $holdUntil === null ? 0 : 1,
                'holdUntil' => $holdUntil === null ? null : self::stored($holdUntil),
                'now' => self::stored($now),
                'machine' => ReservationStates::MACHINE,
                'state' => $holdUntil === null ? ReservationStates::CONFIRMED : ReservationStates::REQUESTED,
                ...($customerId === null ? [] : ['customer' => Uuid::fromHexToBytes($customerId)]),
            ],
        );
    }

    /**
     * Counts the revision up and notes the step; the state is written by the state machine.
     *
     * @param array{day?: string, starts_at?: \DateTimeImmutable, ends_at?: \DateTimeImmutable, freed_at?: ?\DateTimeImmutable, cancelled_at?: ?\DateTimeImmutable, cancelled_by?: ?string, hold_until?: ?\DateTimeImmutable, people?: int, name?: string, phone?: ?string, note?: ?string} $changes
     */
    public function update(string $id, Step $step, array $changes, \DateTimeImmutable $now): void
    {
        $values = array_map(static fn (int|string|\DateTimeImmutable|null $value): int|string|null => $value instanceof \DateTimeImmutable ? self::stored($value) : $value, $changes);
        $this->connection->executeStatement(
            'UPDATE shopbite_reservation SET revision = revision + 1, last_step = :step, updated_at = :now' . self::assignments($values) . ' WHERE id = :id',
            [...$values, 'step' => $step->value, 'now' => self::stored($now), 'id' => Uuid::fromHexToBytes($id)],
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function assignments(array $values): string
    {
        return implode('', array_map(static fn (string $column): string => \sprintf(', %1$s = :%1$s', $column), array_keys($values)));
    }

    /**
     * Notes a step that keeps the state in Shopware's state history, as from this state to itself.
     * The state machine writes nothing for such a step, and cannot: it takes it as done. Without the
     * type of the source, which the oldest supported Shopware has no column for.
     */
    public function noteInHistory(string $id, Step $step, ?string $userId, ?string $integrationId, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'INSERT INTO state_machine_history
                (id, referenced_id, referenced_version_id, state_machine_id, entity_name, from_state_id, to_state_id, action_name, user_id, integration_id, created_at)
             SELECT :historyId, r.id, :version, s.state_machine_id, :entity, s.id, s.id, :step, :user, :integration, :now
             FROM shopbite_reservation r
             INNER JOIN state_machine_state s ON s.id = r.state_id
             WHERE r.id = :id',
            [
                'historyId' => Uuid::randomBytes(),
                'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'entity' => ReservationDefinition::ENTITY_NAME,
                'step' => $step->value,
                'user' => $userId === null ? null : Uuid::fromHexToBytes($userId),
                'integration' => $integrationId === null ? null : Uuid::fromHexToBytes($integrationId),
                'now' => self::stored($now),
                'id' => Uuid::fromHexToBytes($id),
            ],
        );
    }

    /**
     * @param list<string> $tableIds
     */
    public function assign(string $id, array $tableIds): void
    {
        $this->connection->executeStatement('DELETE FROM shopbite_reservation_table_assignment WHERE reservation_id = :id', ['id' => Uuid::fromHexToBytes($id)]);
        foreach ($tableIds as $tableId) {
            $this->connection->executeStatement(
                'INSERT INTO shopbite_reservation_table_assignment (reservation_id, table_id) VALUES (:id, :table)',
                ['id' => Uuid::fromHexToBytes($id), 'table' => Uuid::fromHexToBytes($tableId)],
            );
        }
    }

    /**
     * Rooms with their tables in the order of the restaurant.
     *
     * @return list<array{id: string, name: string, active: bool, tables: list<array{id: string, name: string, minPeople: int, maxPeople: int, active: bool}>}>
     */
    public function rooms(string $salesChannelId): array
    {
        $channel = ['channel' => Uuid::fromHexToBytes($salesChannelId)];
        $tables = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(t.id)) AS id, LOWER(HEX(t.room_id)) AS room_id, t.name, t.min_people, t.max_people, t.active
             FROM shopbite_reservation_table t
             INNER JOIN shopbite_reservation_room room ON room.id = t.room_id
             WHERE room.sales_channel_id = :channel
             ORDER BY t.position, t.id',
            $channel,
        ) as $row) {
            $tables[string()->coerce($row['room_id'])][] = [
                'id' => string()->coerce($row['id']),
                'name' => string()->coerce($row['name']),
                'minPeople' => int()->coerce($row['min_people']),
                'maxPeople' => int()->coerce($row['max_people']),
                'active' => bool()->coerce($row['active']),
            ];
        }

        return array_map(static fn (array $row): array => [
            'id' => string()->coerce($row['id']),
            'name' => string()->coerce($row['name']),
            'active' => bool()->coerce($row['active']),
            'tables' => $tables[string()->coerce($row['id'])] ?? [],
        ], $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(id)) AS id, name, active FROM shopbite_reservation_room WHERE sales_channel_id = :channel ORDER BY position, id',
            $channel,
        ));
    }

    /**
     * How many reservations each table has to come. Tables without one are left out.
     *
     * @return array<string, int>
     */
    public function upcoming(string $salesChannelId, \DateTimeImmutable $now): array
    {
        /** @var array<string, int|string> $counts */
        $counts = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(a.table_id)), COUNT(*)
             FROM shopbite_reservation r
             INNER JOIN state_machine_state s ON s.id = r.state_id
             INNER JOIN shopbite_reservation_table_assignment a ON a.reservation_id = r.id
             WHERE r.sales_channel_id = :channel AND ' . self::TAKES_TABLES . ' AND ' . self::TAKEN_UNTIL . ' > :now
             GROUP BY a.table_id',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'blocking' => ReservationStates::BLOCKING, 'requested' => ReservationStates::REQUESTED, 'now' => self::stored($now)],
            self::IDS,
        );

        return array_map(\intval(...), $counts);
    }

    /**
     * Whether one of the ids is a room or table of another sales channel.
     *
     * @param list<string> $ids
     */
    public function belongToOthers(string $salesChannelId, array $ids): bool
    {
        if ($ids === []) {
            return false;
        }

        return $this->connection->fetchOne(
            'SELECT 1 FROM shopbite_reservation_room WHERE id IN (:ids) AND sales_channel_id <> :channel
             UNION ALL
             SELECT 1 FROM shopbite_reservation_table t INNER JOIN shopbite_reservation_room room ON room.id = t.room_id
             WHERE t.id IN (:ids) AND room.sales_channel_id <> :channel
             LIMIT 1',
            ['ids' => Uuid::fromHexToBytesList($ids), 'channel' => Uuid::fromHexToBytes($salesChannelId)],
            self::IDS,
        ) !== false;
    }

    /**
     * Writes rooms and tables as given and deletes the others of the sales channel.
     */
    public function replaceRooms(string $salesChannelId, RoomPlan $plan, \DateTimeImmutable $now): void
    {
        $channel = Uuid::fromHexToBytes($salesChannelId);
        foreach ($plan->rooms as $position => $room) {
            $this->connection->executeStatement(
                'INSERT INTO shopbite_reservation_room (id, sales_channel_id, name, position, active, created_at)
                 VALUES (:id, :channel, :name, :position, :active, :now)
                 ON DUPLICATE KEY UPDATE name = :name, position = :position, active = :active, updated_at = :now',
                ['id' => Uuid::fromHexToBytes($room['id']), 'channel' => $channel, 'name' => $room['name'], 'position' => $position, 'active' => (int) $room['active'], 'now' => self::stored($now)],
            );
            foreach ($room['tables'] as $tablePosition => $table) {
                $this->connection->executeStatement(
                    'INSERT INTO shopbite_reservation_table (id, room_id, name, min_people, max_people, position, active, created_at)
                     VALUES (:id, :room, :name, :min, :max, :position, :active, :now)
                     ON DUPLICATE KEY UPDATE room_id = :room, name = :name, min_people = :min, max_people = :max, position = :position, active = :active, updated_at = :now',
                    [
                        'id' => Uuid::fromHexToBytes($table['id']),
                        'room' => Uuid::fromHexToBytes($room['id']),
                        'name' => $table['name'],
                        'min' => $table['minPeople'],
                        'max' => $table['maxPeople'],
                        'position' => $tablePosition,
                        'active' => (int) $table['active'],
                        'now' => self::stored($now),
                    ],
                );
            }
        }
        // An id that cannot exist, because an empty list is no valid SQL.
        $kept = static fn (array $ids): array => $ids === [] ? [str_repeat("\0", 16)] : Uuid::fromHexToBytesList($ids);
        $this->connection->executeStatement(
            'DELETE t FROM shopbite_reservation_table t INNER JOIN shopbite_reservation_room room ON room.id = t.room_id
             WHERE room.sales_channel_id = :channel AND t.id NOT IN (:ids)',
            ['channel' => $channel, 'ids' => $kept($plan->tableIds())],
            self::IDS,
        );
        $this->connection->executeStatement(
            'DELETE FROM shopbite_reservation_room WHERE sales_channel_id = :channel AND id NOT IN (:ids)',
            ['channel' => $channel, 'ids' => $kept($plan->roomIds())],
            self::IDS,
        );
        $this->connection->executeStatement(
            'UPDATE shopbite_reservation_settings SET tables_revision = tables_revision + 1, updated_at = :now WHERE sales_channel_id = :channel',
            ['channel' => $channel, 'now' => self::stored($now)],
        );
    }

    /**
     * @return list<string> the sales channels that have a book, switched on or off
     */
    public function salesChannelIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn('SELECT LOWER(HEX(sales_channel_id)) FROM shopbite_reservation_settings');

        return $ids;
    }

    /**
     * Deletes up to $limit reservations that ended before the moment, with their tables (foreign
     * key) and state history.
     *
     * @return int how many
     */
    public function deleteEndedBefore(string $salesChannelId, \DateTimeImmutable $keptSince, int $limit): int
    {
        /** @var list<string> $ids binary */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT r.id FROM shopbite_reservation r INNER JOIN state_machine_state s ON s.id = r.state_id WHERE r.sales_channel_id = :channel AND ' . self::ENDED . ' < :keptSince LIMIT ' . $limit,
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'keptSince' => self::stored($keptSince)],
        );
        if ($ids === []) {
            return 0;
        }
        $this->connection->executeStatement(
            'DELETE FROM state_machine_history WHERE referenced_id IN (:ids) AND entity_name = :entity',
            ['ids' => $ids, 'entity' => ReservationDefinition::ENTITY_NAME],
            self::IDS,
        );
        $this->connection->executeStatement('DELETE FROM shopbite_reservation WHERE id IN (:ids)', ['ids' => $ids], self::IDS);

        return \count($ids);
    }

    /**
     * The state history of reservations that are gone in another way, with their sales channel.
     */
    public function deleteOrphanedHistory(): void
    {
        $this->connection->executeStatement(
            'DELETE h FROM state_machine_history h
             INNER JOIN state_machine m ON m.id = h.state_machine_id AND m.technical_name = :machine
             LEFT JOIN shopbite_reservation r ON r.id = h.referenced_id
             WHERE r.id IS NULL',
            ['machine' => ReservationStates::MACHINE],
        );
    }

    /**
     * Adds the row of a scheduled task as Shopware's TaskRegistry does. One that is there stays.
     *
     * @param class-string<ScheduledTask> $task
     */
    public function schedule(string $task, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'INSERT INTO scheduled_task (id, name, scheduled_task_class, run_interval, default_run_interval, status, next_execution_time, created_at)
             VALUES (:id, :name, :class, :interval, :interval, :status, :now, :now)
             ON DUPLICATE KEY UPDATE id = id',
            [
                'id' => Uuid::randomBytes(),
                'name' => $task::getTaskName(),
                'class' => $task,
                'interval' => $task::getDefaultInterval(),
                'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                'now' => self::stored($now),
            ],
        );
    }

    public function noteDeletion(string $salesChannelId, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE shopbite_reservation_settings SET last_deletion_at = :now WHERE sales_channel_id = :channel',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'now' => self::stored($now)],
        );
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<Reservation>
     */
    private function reservations(string $salesChannelId, string $where, array $parameters, \DateTimeImmutable $keptSince, \DateTimeImmutable $now): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.*, s.technical_name AS state
             FROM shopbite_reservation r
             INNER JOIN state_machine_state s ON s.id = r.state_id
             WHERE ' . $where . ' AND ' . self::ENDED . ' >= :keptSince
             ORDER BY r.starts_at, r.created_at, r.id',
            [...$parameters, 'keptSince' => self::stored($keptSince)],
            self::IDS,
        );
        if ($rows === []) {
            return [];
        }
        $ids = array_column($rows, 'id');

        $tables = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT a.reservation_id, ' . self::tableColumns() . '
             FROM shopbite_reservation_table_assignment a
             INNER JOIN shopbite_reservation_table t ON t.id = a.table_id
             INNER JOIN shopbite_reservation_room room ON room.id = t.room_id
             WHERE a.reservation_id IN (:ids)
             ORDER BY room.position, t.position, t.id',
            ['ids' => $ids],
            self::IDS,
        ) as $row) {
            $tables[string()->coerce($row['reservation_id'])][] = self::table($row);
        }

        // The last row of each reservation wins. Ids count up, for two changes in one millisecond.
        // Rows from a state to itself (noteInHistory()) are no change of the state.
        $changes = $this->connection->fetchAllAssociativeIndexed(
            'SELECT h.referenced_id, h.created_at, u.username, TRIM(CONCAT(u.first_name, \' \', u.last_name)) AS name
             FROM state_machine_history h
             LEFT JOIN `user` u ON u.id = h.user_id
             WHERE h.referenced_id IN (:ids) AND h.entity_name = :entity AND h.from_state_id <> h.to_state_id
             ORDER BY h.created_at, h.id',
            ['ids' => $ids, 'entity' => ReservationDefinition::ENTITY_NAME],
            self::IDS,
        );

        $isWaiting = static fn (array $row): bool => \in_array($row['state'], [ReservationStates::REQUESTED, ReservationStates::EXPIRED], true);
        $phones = array_any($rows, $isWaiting) ? $this->unansweredPhones($salesChannelId, $keptSince, $now) : [];

        return array_map(static function (array $row) use ($tables, $changes, $now, $isWaiting, $phones): Reservation {
            $id = string()->coerce($row['id']);
            $change = $changes[$id] ?? ['created_at' => null, 'username' => null, 'name' => null];
            $name = nullable(string())->coerce($change['name']);
            $changedBy = $name === null || $name === '' ? nullable(string())->coerce($change['username']) : $name;

            $holdUntil = $isWaiting($row) ? self::moment($row['hold_until']) : null;
            $state = string()->coerce($row['state']);
            if ($state === ReservationStates::REQUESTED && $holdUntil <= $now) {
                $state = ReservationStates::EXPIRED;
            }

            $phone = nullable(string())->coerce($row['phone']);
            $sameNumber = null;
            if ($isWaiting($row)) {
                $others = array_diff_key($phones, [Uuid::fromBytesToHex($id) => true]);
                $sameNumber = $phone === null ? 0 : \count(array_keys($others, Entry::normalPhone($phone), true));
            }

            return new Reservation(
                Uuid::fromBytesToHex($id),
                int()->coerce($row['revision']),
                $row['last_step'] === null ? null : Step::tryFrom(string()->coerce($row['last_step'])),
                $state,
                string()->coerce($row['day']),
                self::required($row['starts_at']),
                self::required($row['ends_at']),
                self::freedAt($row),
                int()->coerce($row['people']),
                string()->coerce($row['name']),
                $phone,
                nullable(string())->coerce($row['note']),
                $tables[$id] ?? [],
                self::required($row['created_at']),
                // Expired when the hold time ended, not when the task has written it down.
                $state === ReservationStates::EXPIRED ? $holdUntil : self::moment($change['created_at']),
                $changedBy,
                bool()->coerce($row['is_online']),
                $holdUntil,
                $state === ReservationStates::CANCELLED ? nullable(string())->coerce($row['cancelled_by']) : null,
                $sameNumber,
            );
        }, $rows);
    }

    private static function tableColumns(): string
    {
        return 'LOWER(HEX(t.id)) AS id, t.name, LOWER(HEX(room.id)) AS room_id, room.name AS room_name, t.min_people, t.max_people, (t.active AND room.active) AS active';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function table(array $row): DiningTable
    {
        return new DiningTable(
            string()->coerce($row['id']),
            string()->coerce($row['name']),
            string()->coerce($row['room_id']),
            string()->coerce($row['room_name']),
            int()->coerce($row['min_people']),
            int()->coerce($row['max_people']),
            bool()->coerce($row['active']),
        );
    }

    /**
     * @return array{mode: string, durations: string, days: int}
     */
    private static function settingValues(ReservationSettings $settings): array
    {
        return [
            'mode' => $settings->mode,
            'durations' => json_encode($settings->durations, \JSON_THROW_ON_ERROR),
            'days' => $settings->deleteAfterDays,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function freedAt(array $row): ?\DateTimeImmutable
    {
        return $row['state'] === ReservationStates::SEATED ? self::moment($row['freed_at']) : null;
    }

    private static function required(mixed $stored): \DateTimeImmutable
    {
        return new \DateTimeImmutable(string()->coerce($stored), new \DateTimeZone('UTC'));
    }

    private static function stored(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
