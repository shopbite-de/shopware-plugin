<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Migration\Migration1798675200ReservationRequests;
use ShopBite\Reservation\ReservationStates;
use ShopBite\Tests\Unit\Reservation\FakeConnection;

#[CoversClass(Migration1798675200ReservationRequests::class)]
#[UsesClass(ReservationStates::class)]
class Migration1798675200ReservationRequestsTest extends TestCase
{
    /**
     * A shop with an older version has the tables and the state machine without them; a second run,
     * also after a first one that broke off, changes nothing.
     */
    #[TestWith([false, 9, 3, 7])]
    #[TestWith([true, 0, 0, 0])]
    public function testAddsOnlyWhatIsMissing(bool $isThere, int $alterations, int $states, int $transitions): void
    {
        $inserted = [];
        $connection = new FakeConnection(static function (string $sql, array $parameters) use ($isThere, &$inserted): string|array|int|null {
            if (str_starts_with(trim($sql), 'INSERT')) {
                array_push($inserted, ...array_values($parameters));
            }
            $isAdded = str_contains($sql, 'information_schema') || str_contains($sql, 'SHOW ') || str_contains($sql, 'FROM `state_machine_transition`')
                || \in_array($parameters['technicalName'] ?? null, array_diff(['requested', 'declined', 'expired'], $inserted), true);

            return match (true) {
                $isAdded && !$isThere => null,
                str_contains($sql, 'SHOW ') => ['Field' => 'x'],
                str_contains($sql, 'FROM `language`'), str_contains($sql, 'FROM language') => [str_repeat('a', 16)],
                default => str_repeat('a', 16),
            };
        });
        new Migration1798675200ReservationRequests()->update($connection);

        $count = static fn (string $start): int => \count(array_filter($connection->statements, static fn (string $sql): bool => str_starts_with($sql, $start)));
        self::assertSame($alterations, $count('ALTER TABLE'));
        self::assertSame($states, $count('INSERT INTO state_machine_state ') + $count('INSERT INTO `state_machine_state`'));
        self::assertSame($transitions, $count('INSERT INTO state_machine_transition') + $count('INSERT INTO `state_machine_transition`'));
    }
}
