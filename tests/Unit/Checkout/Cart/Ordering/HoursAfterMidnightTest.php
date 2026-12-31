<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Ordering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\Ordering\OrderingWindow;
use ShopBite\Tests\Unit\BusinessHour\Shop;

/**
 * The second table in the comment of OrderingWindow, and what follows from it: a night is the same in
 * one row and in two, and the answers with and without a wished moment go together.
 */
#[CoversClass(OrderingWindow::class)]
#[UsesNamespace('ShopBite')]
class HoursAfterMidnightTest extends TestCase
{
    private const array NIGHT = [[5, '18:00', '02:00']];
    private const array NIGHT_IN_TWO_ROWS = [[5, '18:00', '24:00'], [6, '00:00', '02:00']];
    private const array OWN_ROW = [[6, '00:00', '02:00']];
    private const array OWN_ROW_AFTER_A_BREAK = [[5, '18:00', '23:30'], [6, '00:00', '02:00']];
    private const array ALL_DAY = [[5, '00:00', '24:00'], [6, '00:00', '24:00']];

    /**
     * 2026-11-20 is a Friday.
     *
     * @return iterable<string, array{list<array{int, string, string}>, ?string, string, string, ?string, string}>
     *     rows, holiday, 00:30 on Saturday ordered on Thursday, on Friday at 20:00, and at 00:05
     *     without and with it as the wished moment
     */
    public static function table(): iterable
    {
        [$friday, $saturday] = ['2026-11-20', '2026-11-21'];
        [$holiday, $wishHoliday] = [OrderingWindow::HOLIDAY, OrderingWindow::WISH_HOLIDAY];

        foreach (['one row' => self::NIGHT, 'two rows' => self::NIGHT_IN_TWO_ROWS] as $name => $rows) {
            yield "A: $name" => [$rows, null, Shop::LATER, Shop::TODAY, null, Shop::TODAY];
            yield "B: $name" => [$rows, $friday, $wishHoliday, $wishHoliday, OrderingWindow::CLOSED, $wishHoliday];
            yield "C: $name" => [$rows, $saturday, Shop::LATER, Shop::TODAY, $holiday, $wishHoliday];
        }
        foreach (['closed before' => self::OWN_ROW, 'a break before' => self::OWN_ROW_AFTER_A_BREAK] as $name => $rows) {
            yield "D: $name" => [$rows, null, Shop::LATER, Shop::LATER, null, Shop::TODAY];
            yield "E: $name" => [$rows, $friday, Shop::LATER, Shop::LATER, null, Shop::TODAY];
            yield "F: $name" => [$rows, $saturday, $wishHoliday, $wishHoliday, $holiday, $wishHoliday];
        }
        yield 'G' => [self::ALL_DAY, null, Shop::LATER, Shop::LATER, null, Shop::TODAY];
        yield 'H' => [self::ALL_DAY, $friday, Shop::LATER, Shop::LATER, null, Shop::TODAY];
        yield 'I' => [self::ALL_DAY, $saturday, $wishHoliday, $wishHoliday, $holiday, $wishHoliday];
    }

    /**
     * @param list<array{int, string, string}> $rows
     */
    #[DataProvider('table')]
    public function testDecisionTable(array $rows, ?string $holiday, string $onThursday, string $onFriday, ?string $closedAfterMidnight, string $afterMidnight): void
    {
        $window = new Shop($rows, $holiday === null ? [] : [$holiday])->window();
        $wish = Shop::berlin('2026-11-21 00:30');

        self::assertSame($onThursday, Shop::answer($window->decide(Shop::berlin('2026-11-19 12:00'), $wish, 14)));
        self::assertSame($onFriday, Shop::answer($window->decide(Shop::berlin('2026-11-20 20:00'), $wish, 14)));
        self::assertSame($closedAfterMidnight, $window->closedReason(Shop::berlin('2026-11-21 00:05')));
        self::assertSame($afterMidnight, Shop::answer($window->decide(Shop::berlin('2026-11-21 00:05'), $wish, 14)));
    }

    /**
     * @return iterable<string, array{0: string, 1?: list<string>, 2?: list<int>, 3?: string}> first day, holidays, days whose evening is closed, closing time
     */
    public static function nights(): iterable
    {
        yield 'an ordinary week' => ['2026-11-18'];
        yield 'a holiday' => ['2026-11-18', ['2026-11-20']];
        yield 'two holidays' => ['2026-11-18', ['2026-11-20', '2026-11-21']];
        yield 'a closed evening' => ['2026-11-18', [], [5]];
        yield 'a closed evening after a holiday' => ['2026-11-18', ['2026-11-19'], [5]];
        yield 'clocks go forward' => ['2027-03-26', [], [], '03:30'];
        yield 'clocks go forward, closing time is skipped' => ['2027-03-26', [], [], '02:30'];
        yield 'clocks go forward after a holiday' => ['2027-03-26', ['2027-03-27'], [], '02:30'];
        yield 'clocks go back' => ['2027-10-29', [], [], '03:30'];
        yield 'clocks go back, closing time comes twice' => ['2027-10-29', [], [], '02:30'];
        yield 'clocks go back after a holiday' => ['2027-10-29', ['2027-10-30'], [], '02:30'];
    }

    /**
     * Without a wished moment every five minutes over four days, with one every three hours for every
     * half hour up to two days ahead: the answer and what is written to the order.
     *
     * @param list<string> $holidays
     * @param list<int>    $closed
     */
    #[DataProvider('nights')]
    public function testANightInTwoRowsIsTheSameAsInOne(string $first, array $holidays = [], array $closed = [], string $closes = '02:00'): void
    {
        $one = $two = [];
        foreach (range(1, 7) as $weekday) {
            $one[] = $two[] = [$weekday, '11:30', '14:00'];
            if (!\in_array($weekday, $closed, true)) {
                $one[] = [$weekday, '17:30', $closes];
                $two[] = [$weekday % 7 + 1, '00:00', $closes];
                $two[] = [$weekday, '17:30', '24:00'];
            }
        }
        [$one, $two] = [new Shop($one, $holidays)->window(), new Shop($two, $holidays)->window()];

        foreach (self::every(300, $first, 4) as $now) {
            self::assertSame($one->closedReason($now), $two->closedReason($now), $now->format(\DATE_ATOM));
            if ($now->getTimestamp() % 10800 !== 0) {
                continue;
            }
            for ($ahead = 0; $ahead <= 2 * 86400; $ahead += 1800) {
                $wish = $now->setTimestamp($now->getTimestamp() + $ahead);
                self::assertEquals($one->decide($now, $wish, 1), $two->decide($now, $wish, 1), $now->format(\DATE_ATOM) . ' for ' . $wish->format(\DATE_ATOM));
            }
        }
    }

    /**
     * An order without a wished moment is taken exactly when some moment of today is, and then a
     * holiday is a holiday to both.
     *
     * @param list<string> $holidays
     * @param list<int>    $closed
     */
    #[DataProvider('nights')]
    public function testAnOrderForNowIsTakenWhenAMomentOfTodayIs(string $first, array $holidays = [], array $closed = [], string $closes = '02:00'): void
    {
        $rows = [[1, '00:00', '02:00'], [2, '00:00', '24:00'], [3, '11:30', '14:00']];
        foreach (array_diff(range(3, 7), $closed) as $weekday) {
            $rows[] = [$weekday, '17:30', $weekday % 2 === 0 ? $closes : '24:00'];
            if ($weekday % 2 !== 0) {
                $rows[] = [$weekday % 7 + 1, '00:00', $closes];
            }
        }
        $window = new Shop($rows, $holidays)->window();

        foreach (self::every(2100, $first, 7) as $now) {
            $answers = [];
            // every opening and closing time is on the half hour
            for ($wish = 1800 * intdiv($now->getTimestamp() + 1799, 1800), $end = $wish + 36 * 3600; $wish <= $end && !\in_array(Shop::TODAY, $answers, true); $wish += 1800) {
                $answers[] = Shop::answer($window->decide($now, $now->setTimestamp($wish), 0));
            }
            $reason = $window->closedReason($now);
            self::assertSame($reason === null, \in_array(Shop::TODAY, $answers, true), $now->format(\DATE_ATOM));
            if ($reason === OrderingWindow::HOLIDAY) {
                self::assertContains(OrderingWindow::WISH_HOLIDAY, $answers, $now->format(\DATE_ATOM));
            }
        }
    }

    /**
     * 11:30-14:00 and 17:30-22:30 every day, no holiday, over a week by a rule that knows nothing of
     * midnight: orders from 00:00 up to 25 minutes before the last closing time.
     */
    public function testAnOrdinaryShopIsOpenForOrdersUntilItsLastClosingTime(): void
    {
        $rows = [];
        foreach (range(1, 7) as $weekday) {
            array_push($rows, [$weekday, '11:30', '14:00'], [$weekday, '17:30', '22:30']);
        }
        $window = new Shop($rows)->window();

        foreach (self::every(300, '2026-11-16', 7) as $now) {
            self::assertSame($now->format('H:i') <= '22:05' ? null : OrderingWindow::CLOSED, $window->closedReason($now), $now->format(\DATE_ATOM));
        }
    }

    /**
     * @return iterable<\DateTimeImmutable>
     */
    private static function every(int $seconds, string $firstDay, int $days): iterable
    {
        $first = Shop::berlin($firstDay);
        for ($at = $first->getTimestamp(), $end = $first->modify("+$days days")->getTimestamp(); $at < $end; $at += $seconds) {
            yield $first->setTimestamp($at);
        }
    }
}
