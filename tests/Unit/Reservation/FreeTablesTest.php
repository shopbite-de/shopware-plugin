<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\DiningTable;
use ShopBite\Reservation\FreeTables;

#[CoversClass(FreeTables::class)]
#[UsesClass(DiningTable::class)]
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

    private static function table(string $id, int $min, int $max): DiningTable
    {
        return new DiningTable($id, $id, 'room', 'Room', $min, $max, true);
    }
}
