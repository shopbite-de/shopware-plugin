<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\DiningTable;
use ShopBite\Reservation\FreeTables;
use ShopBite\Reservation\Guest\GuestTables;
use ShopBite\Reservation\TableUse;

#[CoversClass(GuestTables::class)]
#[UsesClass(FreeTables::class)]
#[UsesClass(TableUse::class)]
#[UsesClass(DiningTable::class)]
class GuestTablesTest extends TestCase
{
    public function testTheBestTableThatFitsAndIsSwitchedOn(): void
    {
        self::assertSame('two', $this->best(2));
        self::assertSame('four', $this->best(2, [self::use('two')]));
        self::assertSame('garden', $this->best(4, [self::use('four')]));
        self::assertNull($this->best(7), 'only on the table that is switched off');
        self::assertSame(6, self::tables()->largestGroup());
        self::assertSame(0, new GuestTables([])->largestGroup());
        self::assertNull(new GuestTables([])->best([], 1, self::at(19), self::at(21), self::at(12)));
    }

    public function testAGuestStaysInTheRoomThatWasOffered(): void
    {
        self::assertSame('garden', $this->best(2, [], 'outside'));
        self::assertNull($this->best(2, [self::use('garden')], 'outside'));
    }

    public function testUnansweredRequestsHoldAtMostHalfOfTheTables(): void
    {
        $one = [self::use('two', isRequest: true)];

        self::assertSame('four', $this->best(2, $one));
        self::assertNull($this->best(2, [...$one, self::use('six', isRequest: true)]), 'two of four');
        // Confirmed ones and requests for another time do not count.
        self::assertSame('garden', $this->best(2, [...$one, self::use('six'), self::use('four')]));
        self::assertSame('four', $this->best(2, [...$one, self::use('six', 10, isRequest: true)]));
        // With a single table the first request gets it.
        self::assertNotNull(new GuestTables([self::table('only', 1, 4)])->best([], 2, self::at(19), self::at(21), self::at(12)));
    }

    /**
     * @param list<TableUse> $uses
     */
    private function best(int $people, array $uses = [], ?string $roomId = null): ?string
    {
        return self::tables()->best($uses, $people, self::at(19), self::at(21), self::at(9), $roomId)?->id;
    }

    private static function tables(): GuestTables
    {
        return new GuestTables([
            self::table('two', 1, 2),
            self::table('four', 1, 4),
            self::table('six', 1, 6),
            self::table('garden', 1, 5, 'outside'),
            self::table('off', 1, 20, active: false),
        ]);
    }

    private static function table(string $id, int $min, int $max, string $room = 'inside', bool $active = true): DiningTable
    {
        return new DiningTable($id, $id, $room, $room, $min, $max, $active);
    }

    private static function use(string $tableId, int $hour = 18, bool $isRequest = false): TableUse
    {
        return new TableUse($tableId, 'r' . $tableId, false, self::at($hour), self::at($hour + 2), null, $isRequest);
    }

    private static function at(int $hour): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2027-01-02T00:00:00Z')->setTime($hour, 0);
    }
}
