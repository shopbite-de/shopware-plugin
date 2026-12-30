<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Migration\Migration1798588800ReservationRestore;
use ShopBite\Reservation\ReservationStates;
use ShopBite\Tests\Unit\Reservation\FakeConnection;

#[CoversClass(Migration1798588800ReservationRestore::class)]
#[UsesClass(ReservationStates::class)]
class Migration1798588800ReservationRestoreTest extends TestCase
{
    /**
     * A shop with version 1.18.0 has the state machine without the transition; a new one, and a
     * second run, have both.
     *
     * @param list<string> $written
     */
    #[TestWith([false, ['INSERT INTO state_machine_transition']])]
    #[TestWith([true, []])]
    public function testAddsOnlyTheMissingTransition(bool $isThere, array $written): void
    {
        $connection = new FakeConnection(static fn (string $sql): ?string => str_contains($sql, 'FROM `state_machine_transition`') && !$isThere ? null : str_repeat('a', 16));
        new Migration1798588800ReservationRestore()->update($connection);

        $writes = array_values(array_filter($connection->statements, static fn (string $sql): bool => preg_match('/^(INSERT|UPDATE|DELETE)/', $sql) === 1));
        self::assertSame($written, array_map(static fn (string $sql): string => substr($sql, 0, 36), $writes));
        self::assertSame(['cancelled', 'confirmed'], array_column(array_filter($connection->parameters, static fn (array $parameters): bool => isset($parameters['stateMachineId'], $parameters['technicalName'])), 'technicalName'));
    }
}
