<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Reservation;
use ShopBite\Reservation\ReservationStore;

/**
 * What the SQL of a customer's list counts as upcoming, and its order. SQLite in memory runs it,
 * because a fake connection cannot sort. MariaDB and MySQL: tests/EndToEnd/reservations.mjs.
 */
#[CoversClass(ReservationStore::class)]
#[UsesNamespace('ShopBite')]
class CustomerListTest extends TestCase
{
    private const string CHANNEL = '0190000000007000800000000000b001';
    private const string CUSTOMER = '0190000000007000800000000000f001';

    /** Name => state, start and end in hours from now, freed. Not in the order of the list. */
    private const array STORED = [
        'over, long ago' => ['confirmed', -30, -28, false],
        'confirmed, later' => ['confirmed', 50, 52, false],
        'freed, its time still runs' => ['seated', -1, 1, true],
        'cancelled, to come' => ['cancelled', 40, 42, false],
        'seated' => ['seated', -1, 2, false],
        'requested, soon' => ['requested', 5, 7, false],
        'declined, to come' => ['declined', 20, 22, false],
        'expired, to come' => ['expired', 10, 12, false],
        'expired, its time still runs' => ['expired', -2, 1, false],
        'over, today' => ['no_show', -5, -3, false],
    ];

    private const array UPCOMING = ['seated', 'requested, soon', 'expired, to come', 'confirmed, later'];
    private const array OTHERS = ['cancelled, to come', 'declined, to come', 'freed, its time still runs', 'expired, its time still runs', 'over, today', 'over, long ago'];

    private \DateTimeImmutable $now;
    private ReservationStore $store;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2027-01-02 12:00:00', new \DateTimeZone('UTC'));
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $sqlite = $connection->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $sqlite);
        $sqlite->sqliteCreateFunction('LEAST', static fn (string ...$values): string => min($values));
        $sqlite->sqliteCreateFunction('CONCAT', static fn (?string ...$values): string => implode('', $values));
        foreach ([
            'shopbite_reservation (id, sales_channel_id, customer_id, state_id, revision, last_step, day, starts_at, ends_at, freed_at, cancelled_at, cancelled_by, hold_until, is_online, people, name, phone, note, created_at)',
            'state_machine_state (id, technical_name)',
            'state_machine_history (id, referenced_id, entity_name, from_state_id, to_state_id, user_id, created_at)',
            '`user` (id, username, first_name, last_name)',
            'shopbite_reservation_table_assignment (reservation_id, table_id)',
            'shopbite_reservation_table (id, room_id, name, min_people, max_people, position, active)',
            'shopbite_reservation_room (id, name, position, active)',
        ] as $table) {
            $connection->executeStatement('CREATE TABLE ' . $table);
        }
        foreach (array_unique(array_column(self::STORED, 0)) as $state) {
            $connection->insert('state_machine_state', ['id' => $state, 'technical_name' => $state]);
        }
        foreach (array_keys(self::STORED) as $index => $name) {
            $this->insert($connection, $index, $name, self::CUSTOMER);
        }
        $this->insert($connection, 90, 'seated', '0190000000007000800000000000f002');
        $this->store = new ReservationStore($connection);
    }

    public function testUpcomingOnesFirstTheNextAtTheTopThenTheLatest(): void
    {
        self::assertSame([...self::UPCOMING, ...self::OTHERS], $this->names(50, 0));
    }

    public function testThePagesContinueEachOther(): void
    {
        self::assertSame([...self::UPCOMING, ...self::OTHERS], [...$this->names(3, 0), ...$this->names(3, 3), ...$this->names(3, 6), ...$this->names(3, 9)]);
    }

    public function testTheCountKnowsTheSameUpcomingOnes(): void
    {
        self::assertSame(
            ['total' => \count(self::STORED), 'upcoming' => \count(self::UPCOMING)],
            $this->store->countOfCustomer(self::CHANNEL, self::CUSTOMER, $this->now->modify('-30 days'), $this->now),
        );
    }

    /**
     * @return list<string>
     */
    private function names(int $limit, int $offset): array
    {
        return array_map(
            static fn (Reservation $reservation): string => $reservation->name,
            $this->store->ofCustomer(self::CHANNEL, self::CUSTOMER, $limit, $offset, $this->now->modify('-30 days'), $this->now),
        );
    }

    /**
     * @param key-of<self::STORED> $name
     */
    private function insert(Connection $connection, int $index, string $name, string $customerId): void
    {
        [$state, $start, $end, $isFreed] = self::STORED[$name];
        $at = fn (int $hours): string => $this->now->modify($hours . ' hours')->format('Y-m-d H:i:s.v');
        $connection->insert('shopbite_reservation', [
            'id' => hex2bin(\sprintf('%032x', $index + 1)),
            'sales_channel_id' => hex2bin(self::CHANNEL),
            'customer_id' => hex2bin($customerId),
            'state_id' => $state,
            'revision' => 1,
            'day' => '2027-01-02',
            'starts_at' => $at($start),
            'ends_at' => $at($end),
            'freed_at' => $isFreed ? $at(0) : null,
            'cancelled_at' => $at(-1),
            'hold_until' => $at($state === 'requested' ? 1 : -1),
            'is_online' => 1,
            'people' => 2,
            'name' => $name,
            'created_at' => $at(-40),
            // The list of ids is bound as binary, and SQLite compares the type too.
        ], ['id' => ParameterType::BINARY]);
    }
}
