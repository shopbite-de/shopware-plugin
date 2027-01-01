<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Deletion\DeleteOldReservationsTask;
use ShopBite\Reservation\Entry;
use ShopBite\Reservation\Reservation;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationSettings;
use ShopBite\Reservation\ReservationStore;
use ShopBite\Reservation\TableUse;

#[CoversClass(ReservationStore::class)]
#[UsesClass(Entry::class)]
#[UsesClass(Reservation::class)]
#[UsesClass(ReservationRefused::class)]
#[UsesClass(TableUse::class)]
#[UsesClass(DeleteOldReservationsTask::class)]
#[UsesClass(ReservationSettings::class)]
class ReservationStoreTest extends TestCase
{
    private const string CHANNEL = '0190000000007000800000000000b001';
    private const string ID = '0190000000007000800000000000c001';

    /** The column "ends it early" of states(); tests/EndToEnd/reservations.mjs runs it in a database. */
    private const string ENDED = "LEAST(r.ends_at, COALESCE(CASE WHEN s.technical_name IN ('cancelled', 'declined') THEN r.cancelled_at WHEN s.technical_name IN ('requested', 'expired') THEN r.hold_until END, r.ends_at))";

    public function testTheLockIsTheFirstStatementOfTheTransaction(): void
    {
        $connection = new FakeConnection(static fn (): null => null);
        new ReservationStore($connection)->locked(self::CHANNEL, static fn (): int => $connection->executeStatement('WORK'));

        self::assertSame([
            'SET SESSION innodb_lock_wait_timeout = 5',
            'BEGIN',
            'SELECT * FROM shopbite_reservation_settings WHERE sales_channel_id = :channel FOR UPDATE',
            'WORK',
            'COMMIT',
            'SET SESSION innodb_lock_wait_timeout = DEFAULT',
        ], $connection->statements);
    }

    public function testAMissingRowIsMadeInsideWithTheSameLimitOfWaiting(): void
    {
        $connection = new FakeConnection(static fn (): null => null);
        new ReservationStore($connection)->locked(self::CHANNEL, static fn (): null => null, new \DateTimeImmutable());

        self::assertSame('BEGIN', $connection->statements[1]);
        self::assertStringStartsWith('INSERT INTO shopbite_reservation_settings', $connection->statements[2]);
        self::assertStringEndsWith('FOR UPDATE', $connection->statements[3]);
    }

    /**
     * @return iterable<string, array{\Throwable, int, bool, bool}> thrown, nesting level left, busy, new connection
     */
    public static function failures(): iterable
    {
        $driver = static fn (int $code): AbstractException => new class ('', null, $code) extends AbstractException {};
        $deadlock = new DeadlockException($driver(1213), null);
        yield 'waited too long' => [new LockWaitTimeoutException($driver(1205), null), 0, true, false];
        yield 'deadlock' => [$deadlock, 0, true, false];
        yield 'deadlock in a nested transaction: its savepoint is gone' => [new DriverException($driver(1305), null), 2, true, true];
        yield 'a row that was changed without the lock: MariaDB' => [new \RuntimeException('', 0, new DriverException($driver(1020), null)), 0, true, false];
        yield 'deadlock hidden behind another exception' => [new \RuntimeException('', 0, $deadlock), 1, true, true];
        yield 'anything else' => [new \RuntimeException('else'), 0, false, false];
        yield 'anything else with a transaction left' => [new \RuntimeException('else'), 1, false, true];
    }

    #[DataProvider('failures')]
    public function testLostLockIsBusyAndLeavesNoTransaction(\Throwable $thrown, int $level, bool $isBusy, bool $isClosed): void
    {
        $connection = new FakeConnection(static fn (): null => null);
        $connection->levelAfterFailure = $level;
        $runs = 0;

        try {
            new ReservationStore($connection)->locked(self::CHANNEL, static function () use ($thrown, &$runs): never {
                ++$runs;

                throw $thrown;
            });
        } catch (\Throwable $exception) {
            self::assertSame(1, $runs, 'not tried again');
            self::assertSame(0, $connection->getTransactionNestingLevel());
            self::assertSame($isClosed, \in_array('CLOSE', $connection->statements, true));
            if ($isBusy) {
                self::assertInstanceOf(ReservationRefused::class, $exception);
                self::assertSame(ReservationRefused::BUSY, $exception->errorCode);
            } else {
                self::assertSame($thrown, $exception);
            }

            return;
        }
        self::fail('Nothing thrown.');
    }

    public function testEveryReadLeavesOutWhatIsPastItsDeletionPeriod(): void
    {
        $since = new \DateTimeImmutable('2027-01-02T12:00:00+01:00');
        foreach ([
            static fn (ReservationStore $store): mixed => $store->find(self::CHANNEL, self::ID, $since, $since),
            static fn (ReservationStore $store): mixed => $store->ofDays(self::CHANNEL, '2027-01-01', '2027-01-02', $since, $since),
        ] as $read) {
            $connection = new FakeConnection(static fn (): null => null);
            $read(new ReservationStore($connection));

            self::assertStringContainsString('AND ' . self::ENDED . ' >= :keptSince', $connection->statements[0]);
            self::assertSame('2027-01-02 11:00:00.000', $connection->parameters[0]['keptSince']);
        }
    }

    /**
     * What a stored field says in which state. Everywhere else it is left from an earlier state:
     * Shopware's own state route changes the state and nothing else.
     *
     * | state     | ends it early | freed_at | cancelled_by | hold_until |
     * | --------- | ------------- | -------- | ------------ | ---------- |
     * | requested | hold_until    | -        | -            | counts     |
     * | expired   | hold_until    | -        | -            | counts     |
     * | declined  | cancelled_at  | -        | -            | -          |
     * | cancelled | cancelled_at  | -        | counts       | -          |
     * | confirmed | -             | -        | -            | -          |
     * | seated    | -             | counts   | -            | -          |
     * | no_show   | -             | -        | -            | -          |
     *
     * @return iterable<string, array{string, bool, bool, bool}> state, then the last three columns
     */
    public static function states(): iterable
    {
        yield 'requested' => ['requested', false, false, true];
        yield 'expired' => ['expired', false, false, true];
        yield 'declined' => ['declined', false, false, false];
        yield 'cancelled' => ['cancelled', false, true, false];
        yield 'confirmed' => ['confirmed', false, false, false];
        yield 'seated' => ['seated', true, false, false];
        yield 'no_show' => ['no_show', false, false, false];
    }

    #[DataProvider('states')]
    public function testAFieldLeftFromAnEarlierStateSaysNothing(string $state, bool $isFreed, bool $isCancelledBy, bool $isHeld): void
    {
        $now = new \DateTimeImmutable('2027-01-02T12:00:00Z');
        $connection = new FakeConnection(static fn (string $sql): ?array => str_contains($sql, 'SELECT r.*') ? [[
            'id' => hex2bin(self::ID),
            'revision' => '3',
            'last_step' => null,
            'state' => $state,
            'day' => '2027-01-02',
            'starts_at' => '2027-01-02 19:00:00.000',
            'ends_at' => '2027-01-02 21:00:00.000',
            'freed_at' => '2027-01-02 11:00:00.000',
            'people' => '2',
            'name' => 'Anna Muster',
            'phone' => null,
            'note' => null,
            'is_online' => '1',
            'hold_until' => '2027-01-02 13:00:00.000',
            'cancelled_at' => '2027-01-02 11:00:00.000',
            'cancelled_by' => 'guest',
            'created_at' => '2027-01-01 00:00:00.000',
        ]] : null);
        $reservation = new ReservationStore($connection)->find(self::CHANNEL, self::ID, $now, $now);

        self::assertNotNull($reservation);
        self::assertSame([$isFreed, $isCancelledBy, $isHeld], [$reservation->freedAt !== null, $reservation->cancelledBy !== null, $reservation->holdUntil !== null]);
    }

    public function testATableIsFreedOnlyWhileItsGuestsAreSeated(): void
    {
        $from = new \DateTimeImmutable('2027-01-02T19:30:00Z');
        foreach (['seated' => false, 'confirmed' => true] as $state => $isTaken) {
            $connection = new FakeConnection(static fn (): array => [[
                'table_id' => 't',
                'reservation_id' => self::ID,
                'state' => $state,
                'starts_at' => '2027-01-02 19:00:00.000',
                'ends_at' => '2027-01-02 21:00:00.000',
                'freed_at' => '2027-01-02 19:10:00.000',
            ]]);
            [$use] = new ReservationStore($connection)->tableUses(self::CHANNEL, $from, $from->modify('+2 hours'), null, $from);

            self::assertSame($isTaken, $use->takes($from, $from->modify('+2 hours')), $state);
        }

        $connection = new FakeConnection(static fn (): null => null);
        new ReservationStore($connection)->upcoming(self::CHANNEL, $from);
        self::assertStringContainsString("LEAST(r.ends_at, COALESCE(CASE WHEN s.technical_name = 'seated' THEN r.freed_at END, r.ends_at)) > :now", $connection->statements[0]);
    }

    public function testReservationsTakeTablesAndRequestsOnlyWhileTheirHoldTimeRuns(): void
    {
        $connection = new FakeConnection(static fn (): null => null);
        $from = new \DateTimeImmutable('2027-01-02T19:00:00Z');
        new ReservationStore($connection)->tableUses(self::CHANNEL, $from, $from->modify('+2 hours'), null, $from);

        self::assertStringContainsString('s.technical_name IN (:blocking) AND (s.technical_name <> :requested OR r.hold_until > :now)', $connection->statements[0]);
        self::assertSame(['requested', '2027-01-02 19:00:00.000'], [$connection->parameters[0]['requested'], $connection->parameters[0]['now']]);
        // Seated early: planned for after the visit, but there now.
        self::assertStringContainsString('(r.starts_at < :to OR s.technical_name = :seated)', $connection->statements[0]);
        self::assertSame(['requested', 'confirmed', 'seated'], $connection->parameters[0]['blocking']);
        self::assertSame('seated', $connection->parameters[0]['seated']);
    }

    public function testATaskIsAddedAsShopwareDoesItAndNeverChanged(): void
    {
        $connection = new FakeConnection(static fn (): null => null);
        new ReservationStore($connection)->schedule(DeleteOldReservationsTask::class, new \DateTimeImmutable('2027-01-02T19:00:00Z'));

        self::assertCount(1, $connection->statements);
        self::assertStringStartsWith('INSERT INTO scheduled_task (id, name, scheduled_task_class, run_interval, default_run_interval, status, next_execution_time, created_at)', $connection->statements[0]);
        self::assertStringEndsWith('ON DUPLICATE KEY UPDATE id = id', $connection->statements[0]);
        self::assertSame([
            'name' => 'shopbite.reservation.delete_old',
            'class' => DeleteOldReservationsTask::class,
            'interval' => 86400,
            'status' => 'scheduled',
            'now' => '2027-01-02 19:00:00.000',
        ], \array_slice($connection->parameters[0], 1));
    }

    public function testDeletionTakesTheStateHistoryAlong(): void
    {
        $connection = new FakeConnection(static fn (string $sql): ?array => str_starts_with($sql, 'SELECT') ? ['one', 'two'] : null);
        $deleted = new ReservationStore($connection)->deleteEndedBefore(self::CHANNEL, new \DateTimeImmutable('2027-01-02T12:00:00Z'), 200);

        self::assertSame(2, $deleted);
        self::assertStringContainsString(self::ENDED . ' < :keptSince LIMIT 200', $connection->statements[0]);
        self::assertSame([
            'DELETE FROM state_machine_history WHERE referenced_id IN (:ids) AND entity_name = :entity',
            'DELETE FROM shopbite_reservation WHERE id IN (:ids)',
        ], \array_slice($connection->statements, 1));
        self::assertSame(['ids' => ['one', 'two'], 'entity' => 'shopbite_reservation'], $connection->parameters[1]);
        self::assertSame(['ids' => ['one', 'two']], $connection->parameters[2]);
    }

    public function testOrphanedHistoryIsOnlyThatOfTheOwnStateMachine(): void
    {
        $connection = new FakeConnection(static fn (): null => null);
        new ReservationStore($connection)->deleteOrphanedHistory();

        self::assertStringContainsString('m.technical_name = :machine LEFT JOIN shopbite_reservation r ON r.id = h.referenced_id WHERE r.id IS NULL', $connection->statements[0]);
        self::assertSame(['machine' => 'shopbite_reservation.state'], $connection->parameters[0]);
    }
}
