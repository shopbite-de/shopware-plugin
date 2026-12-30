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
        yield 'too many for one table: two together' => [9, ['T5', 'T3'], ['T5', 'T2', 'T3', 'T4']];
        yield 'too many for all tables' => [17, [], ['T5', 'T2', 'T3', 'T4']];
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

    /**
     * Rooms with the largest numbers of people of their free tables, e.g. A4 = a table for up to 4 in room A.
     *
     * @return iterable<string, array{int, list<string>, list<string>, 3?: list<string>}>
     */
    public static function largeParties(): iterable
    {
        yield 'the last table is the smallest that is enough' => [6, ['A2', 'A4', 'A3'], ['A4', 'A2']];
        yield 'as many as it takes' => [9, ['A2', 'A4', 'A3'], ['A4', 'A3', 'A2']];
        yield 'never from two rooms' => [6, ['A4', 'B2'], []];
        yield 'the room that needs fewer tables' => [6, ['A2', 'A2', 'A2', 'B4', 'B4'], ['B4', 'B4']];
        yield 'the room with fewer empty seats' => [6, ['A4', 'A4', 'B4', 'B2'], ['B4', 'B2']];
        yield 'equal rooms: the order of the restaurant' => [6, ['B4', 'B2', 'A4', 'A2'], ['B4', 'B2']];
        yield 'a free table is large enough, but for more people: the staff decides' => [3, ['A2', 'A2', 'A8'], []];
        yield 'not where guests stay longer' => [4, ['A2', 'A2', 'B2', 'B2', 'B2'], ['B2', 'B2'], ['A2']];
        yield 'where guests stay longer rather than nowhere' => [4, ['A2', 'A2'], ['A2', 'A2'], ['A2']];
        yield 'more tables than an entry can have' => [21, array_fill(0, 30, 'A1'), []];
        yield 'as many tables as an entry can have' => [20, array_fill(0, 30, 'A1'), array_fill(0, 20, 'A1')];
    }

    /**
     * @param list<string> $tables
     * @param list<string> $expected
     * @param list<string> $stillSeated
     */
    #[DataProvider('largeParties')]
    public function testSeveralTablesOfOneRoomForAGroup(int $people, array $tables, array $expected, array $stillSeated = []): void
    {
        $free = [];
        foreach ($tables as $index => $table) {
            $max = (int) substr($table, 1);
            $free[] = new DiningTable($table . '-' . $index, $table, $table[0], $table[0], $max === 8 ? 5 : 1, $max, true);
        }
        $marked = [];
        foreach ($free as $table) {
            if (\in_array($table->name, $stillSeated, true)) {
                $marked[$table->id] = 'r1';
            }
        }
        $freeTables = new FreeTables($free, $people, $marked);
        $suggested = $freeTables->suggestedIds();

        self::assertSame($expected, array_map(static fn (string $id): string => explode('-', $id)[0], $suggested));
        self::assertSame(\count($suggested), \count(array_unique($suggested)));
        self::assertSame([], $freeTables->missing($suggested));
        self::assertSame(array_intersect($expected, $stillSeated) !== [], $freeTables->isStillSeated($suggested));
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
