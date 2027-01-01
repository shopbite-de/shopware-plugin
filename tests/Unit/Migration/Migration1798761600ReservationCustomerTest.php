<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ShopBite\Migration\Migration1798761600ReservationCustomer;
use ShopBite\Tests\Unit\Reservation\FakeConnection;

#[CoversClass(Migration1798761600ReservationCustomer::class)]
class Migration1798761600ReservationCustomerTest extends TestCase
{
    /**
     * A second run changes nothing, and one after a run that broke off does only the rest. In a real
     * database: tests/EndToEnd/reservations.mjs.
     *
     * @param list<string> $there
     * @param list<string> $added
     */
    #[TestWith([[], ['COLUMN', 'INDEX', 'CONSTRAINT']])]
    #[TestWith([['customer_id'], ['INDEX', 'CONSTRAINT']])]
    #[TestWith([['customer_id', 'idx.shopbite_reservation.customer'], ['CONSTRAINT']])]
    #[TestWith([['customer_id', 'idx.shopbite_reservation.customer', 'fk.shopbite_reservation.customer_id'], []])]
    public function testAddsOnlyWhatIsMissing(array $there, array $added): void
    {
        $connection = new FakeConnection(static fn (string $sql, array $parameters): ?array => array_any(
            $there,
            static fn (string $name): bool => \in_array($name, $parameters, true) || str_contains($sql, "'" . $name . "'"),
        ) ? ['Field' => 'x'] : null);
        new Migration1798761600ReservationCustomer()->update($connection);

        $alterations = array_values(array_filter($connection->statements, static fn (string $sql): bool => str_starts_with($sql, 'ALTER TABLE')));
        self::assertSame($added, array_map(static fn (string $sql): string => explode(' ', $sql)[4], $alterations));
        if (\in_array('CONSTRAINT', $added, true)) {
            self::assertStringContainsString('REFERENCES `customer` (`id`) ON DELETE SET NULL', $alterations[\count($alterations) - 1]);
        }
    }
}
