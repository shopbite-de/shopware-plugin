<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Deletion\ReservationDeletion;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationSettings;
use ShopBite\Reservation\ReservationStore;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ReservationDeletion::class)]
#[UsesClass(ReservationStore::class)]
#[UsesClass(ReservationSettings::class)]
#[UsesClass(ReservationRefused::class)]
class ReservationDeletionTest extends TestCase
{
    private const string A = '0190000000007000800000000000b001';
    private const string B = '0190000000007000800000000000b002';

    public function testTheRunIsNotedOnlyWhenEverythingIsGone(): void
    {
        $batches = [200, 200, 3];
        $connection = new FakeConnection(static function (string $sql) use (&$batches): ?array {
            return match (true) {
                str_contains($sql, 'FROM shopbite_reservation_settings') && !str_contains($sql, 'FOR UPDATE') => [self::A],
                str_starts_with($sql, 'SELECT r.id') => array_fill(0, (int) array_shift($batches), 'id'),
                default => null,
            };
        });
        new ReservationDeletion(new ReservationStore($connection), new MockClock('2027-01-02T03:00:00Z'))->run();

        $steps = array_values(array_filter($connection->statements, static fn (string $sql): bool => preg_match('/^(BEGIN|COMMIT|DELETE FROM shopbite|UPDATE)/', $sql) === 1));
        $delete = 'DELETE FROM shopbite_reservation WHERE id IN (:ids)';
        self::assertSame([
            'BEGIN', $delete, 'COMMIT',
            'BEGIN', $delete, 'COMMIT',
            'BEGIN', $delete, 'UPDATE shopbite_reservation_settings SET last_deletion_at = :now WHERE sales_channel_id = :channel', 'COMMIT',
        ], $steps);
    }

    public function testABusyRestaurantKeepsNoOtherFromBeingCleanedAndIsReported(): void
    {
        $connection = new FakeConnection(static function (string $sql, array $parameters): ?array {
            if (str_contains($sql, 'FOR UPDATE') && $parameters['channel'] === hex2bin(self::A)) {
                throw new LockWaitTimeoutException(new class ('', null, 1205) extends AbstractException {}, null);
            }

            return str_contains($sql, 'FROM shopbite_reservation_settings') && !str_contains($sql, 'FOR UPDATE') ? [self::A, self::B] : null;
        });

        try {
            new ReservationDeletion(new ReservationStore($connection), new MockClock())->run();
            self::fail('The task has to fail, so that Shopware shows it.');
        } catch (ReservationRefused $refused) {
            self::assertSame(ReservationRefused::BUSY, $refused->errorCode);
        }
        $noted = $connection->position('SET last_deletion_at');
        self::assertNotNull($noted);
        self::assertSame(hex2bin(self::B), $connection->parameters[$noted]['channel']);
        self::assertNotNull($connection->position('DELETE h FROM state_machine_history'));
    }
}
