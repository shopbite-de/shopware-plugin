<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\TableUse;

/**
 * The table in the doc comment of TableUse. The reservation is always planned from 19:00 to 21:00.
 */
#[CoversClass(TableUse::class)]
class TableUseTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, ?string, string, string, bool}> seated, freed, from, to, taken
     */
    public static function visits(): iterable
    {
        yield 'confirmed: a visit in between' => [false, null, '19:30', '20:00', true];
        yield 'confirmed: up to its start' => [false, null, '17:00', '19:00', false];
        yield 'confirmed: over its start' => [false, null, '17:00', '19:01', true];
        yield 'confirmed: until its last minute' => [false, null, '20:59', '22:00', true];
        yield 'confirmed: from its end on' => [false, null, '21:00', '22:00', false];
        yield 'seated: like confirmed after the start' => [true, null, '20:00', '22:00', true];
        yield 'seated early: long before the start' => [true, null, '17:15', '18:45', true];
        yield 'seated: from the planned end on, although they stay' => [true, null, '21:00', '22:00', false];
        yield 'freed: from that moment on' => [true, '20:00', '20:00', '21:00', false];
        yield 'freed: before that moment' => [true, '20:00', '19:59', '21:00', true];
        yield 'seated early and freed before the start' => [true, '18:00', '18:00', '20:00', false];
        yield 'freed after the planned end' => [true, '21:30', '21:10', '22:00', false];
    }

    #[DataProvider('visits')]
    public function testTakes(bool $isSeated, ?string $freedAt, string $from, string $to, bool $expected): void
    {
        self::assertSame($expected, self::use($isSeated, $freedAt)->takes(self::at($from), self::at($to)));
    }

    /**
     * @return iterable<string, array{bool, ?string, string, string, bool}> seated, freed, from, now, overstayed
     */
    public static function overstays(): iterable
    {
        yield 'before the planned end' => [true, null, '21:00', '20:59', false];
        yield 'from the planned end on' => [true, null, '21:00', '21:00', true];
        yield 'for a visit almost three hours later' => [true, null, '23:59', '21:10', true];
        yield 'not for one three hours later' => [true, null, '24:00', '21:10', false];
        yield 'not when freed' => [true, '21:05', '21:10', '21:10', false];
        yield 'not when nobody came' => [false, null, '21:10', '21:10', false];
    }

    #[DataProvider('overstays')]
    public function testOverstay(bool $isSeated, ?string $freedAt, string $from, string $now, bool $expected): void
    {
        self::assertSame($expected, self::use($isSeated, $freedAt)->isOverstayed(self::at($from), self::at($now)));
    }

    private static function use(bool $isSeated, ?string $freedAt): TableUse
    {
        return new TableUse('t', 'r', $isSeated, self::at('19:00'), self::at('21:00'), $freedAt === null ? null : self::at($freedAt));
    }

    private static function at(string $time): \DateTimeImmutable
    {
        [$hour, $minute] = explode(':', $time);

        return new \DateTimeImmutable('2027-01-02T00:00:00+01:00')->setTime((int) $hour, (int) $minute);
    }
}
