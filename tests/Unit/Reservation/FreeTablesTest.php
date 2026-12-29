<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\DiningTable;
use ShopBite\Reservation\FreeTables;
use ShopBite\Reservation\TableUse;

#[CoversClass(FreeTables::class)]
#[UsesClass(DiningTable::class)]
#[UsesClass(TableUse::class)]
class FreeTablesTest extends TestCase
{
    /**
     * @return iterable<string, array{int, list<string>, list<string>}>
     */
    public static function parties(): iterable
    {
        yield 'smallest that fits' => [2, ['T2'], ['T2', 'T3', 'T4', 'T5']];
        yield 'fewest empty seats, then the order of the restaurant' => [4, ['T3'], ['T3', 'T4', 'T5', 'T2']];
        yield 'smallest number of people counts' => [1, ['T2'], ['T2', 'T5', 'T3', 'T4']];
        yield 'larger table' => [6, ['T5'], ['T5', 'T2', 'T3', 'T4']];
        yield 'nothing fits: nothing suggested, the staff puts tables together' => [9, [], ['T5', 'T2', 'T3', 'T4']];
    }

    /**
     * @param list<string> $suggested
     * @param list<string> $order
     */
    #[DataProvider('parties')]
    public function testBestTableFirst(int $people, array $suggested, array $order): void
    {
        $free = new FreeTables([self::table('T5', 4, 6), self::table('T2', 1, 2), self::table('T3', 2, 4), self::table('T4', 2, 4)], $people);

        self::assertSame($suggested, $free->suggestedIds());
        self::assertSame($order, array_column($free->toArray()['freeTables'], 'id'));
    }

    public function testNamesWhatIsNotFree(): void
    {
        $free = new FreeTables([self::table('T2', 1, 2)], 2);

        self::assertSame([], $free->missing(['T2']));
        self::assertSame(['T9'], $free->missing(['T2', 'T9']));
    }

    public function testNothingFree(): void
    {
        self::assertSame(['suggestedTableIds' => [], 'freeTables' => []], new FreeTables([], 2)->toArray());
    }

    public function testWhereGuestsStayLongerComesLastOfThoseThatFit(): void
    {
        $tables = [self::table('T1', 1, 2), self::table('T2', 1, 4), self::table('T3', 4, 6)];
        $free = new FreeTables($tables, 2, ['T1' => 'r1', 'T3' => 'r3']);

        self::assertSame(['T2'], $free->suggestedIds());
        self::assertSame(['T2' => null, 'T1' => 'r1', 'T3' => 'r3'], array_column($free->toArray()['freeTables'], 'stillSeated', 'id'));
        self::assertSame(['T1'], new FreeTables([$tables[0]], 2, ['T1' => 'r1'])->suggestedIds(), 'better than none');
    }

    public function testSwitchedOffTableStaysForTheReservationThatHasIt(): void
    {
        $tables = [self::table('T1', 1, 2, false), self::table('T2', 1, 2, false), self::table('T3', 1, 2)];
        $from = new \DateTimeImmutable('2027-01-02T19:00:00+01:00');
        $ids = static fn (FreeTables $free): array => array_column($free->toArray()['freeTables'], 'id');
        $taken = new TableUse('T1', 'other', false, $from, $from->modify('+1 hour'), null);

        self::assertSame(['T3'], $ids(FreeTables::among($tables, [], [], 2, $from, $from->modify('+2 hours'), $from)));
        self::assertSame(['T1', 'T3'], $ids(FreeTables::among($tables, [], ['T1'], 2, $from, $from->modify('+2 hours'), $from)));
        self::assertSame(['T3'], $ids(FreeTables::among($tables, [$taken], ['T1'], 2, $from, $from->modify('+2 hours'), $from)));
    }

    private static function table(string $id, int $min, int $max, bool $active = true): DiningTable
    {
        return new DiningTable($id, $id, 'room', 'Room', $min, $max, $active);
    }
}
