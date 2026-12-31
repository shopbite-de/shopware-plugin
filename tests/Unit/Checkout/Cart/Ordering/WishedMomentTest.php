<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Ordering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\BusinessHourEntity;
use ShopBite\Checkout\Cart\Ordering\OrderingWindow;
use ShopBite\Checkout\Cart\Ordering\Preorder;
use ShopBite\Checkout\Cart\Ordering\WishDecision;
use ShopBite\Holiday\HolidayCollection;
use ShopBite\Holiday\HolidayEntity;

/**
 * The decision table in the comment of OrderingWindow, row by row.
 */
#[CoversClass(OrderingWindow::class)]
#[CoversClass(WishDecision::class)]
#[CoversClass(Preorder::class)]
class WishedMomentTest extends TestCase
{
    private const string TODAY = 'order of today';
    private const string LATER = 'order for a later day';

    /**
     * Two openings on Monday, Tuesday closed, one over midnight on Friday, Saturday up to 24:00.
     */
    private const array WEEK = [
        [1, '11:30', '14:00'],
        [1, '17:00', '22:00'],
        [3, '17:00', '22:00'],
        [4, '17:00', '22:00'],
        [5, '18:00', '02:00'],
        [6, '17:00', '24:00'],
    ];

    /**
     * 2026-11-16 is a Monday. Lead time 30 minutes, times in Berlin.
     *
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: string, 4?: list<string>}>
     */
    public static function week(): iterable
    {
        yield '2: a quarter of an hour ago' => ['2026-11-16 12:00', '2026-11-16 11:45', 14, OrderingWindow::WISH_PAST];
        yield '2: yesterday' => ['2026-11-16 12:00', '2026-11-15 18:00', 14, OrderingWindow::WISH_PAST];
        yield '2: year 1' => ['2026-11-16 12:00', '0001-01-01 12:00', 14, OrderingWindow::WISH_PAST];

        yield '3: today is a holiday' => ['2026-11-16 10:00', '2026-11-16 12:30', 14, OrderingWindow::WISH_HOLIDAY, ['2026-11-16']];
        yield '3: last night, which was a holiday' => ['2026-11-21 00:10', '2026-11-21 01:00', 14, OrderingWindow::WISH_HOLIDAY, ['2026-11-20']];
        yield '3: last night runs into a holiday' => ['2026-11-21 00:10', '2026-11-21 01:00', 14, OrderingWindow::WISH_HOLIDAY, ['2026-11-21']];

        yield '4: sooner than the lead time' => ['2026-11-16 12:00', '2026-11-16 12:24', 0, OrderingWindow::WISH_TOO_SOON];
        yield '4: too soon before closing' => ['2026-11-16 21:50', '2026-11-16 22:00', 0, OrderingWindow::WISH_TOO_SOON];

        yield '5: as soon as possible' => ['2026-11-16 12:00', '2026-11-16 12:30', 0, self::TODAY];
        yield '5: within the grace' => ['2026-11-16 12:00:59', '2026-11-16 12:25', 0, self::TODAY];
        yield '5: at opening time, before opening' => ['2026-11-16 09:00', '2026-11-16 11:30', 0, self::TODAY];
        yield '5: at closing time' => ['2026-11-16 12:00', '2026-11-16 14:00', 0, self::TODAY];
        yield '5: the second opening of today' => ['2026-11-16 12:00', '2026-11-16 19:00', 0, self::TODAY];
        yield '5: tonight after midnight' => ['2026-11-20 20:00', '2026-11-21 00:30', 0, self::TODAY];
        yield '5: tonight after midnight, tomorrow is a holiday' => ['2026-11-20 20:00', '2026-11-21 00:30', 0, self::TODAY, ['2026-11-21']];
        yield '5: last night is still open' => ['2026-11-21 00:10', '2026-11-21 02:00', 0, self::TODAY];
        yield '5: this evening, asked after midnight' => ['2026-11-21 00:10', '2026-11-21 18:00', 0, self::TODAY];
        yield '5: closing at midnight' => ['2026-11-21 20:00', '2026-11-22 00:00', 0, self::TODAY];
        yield '5: today also with later days allowed' => ['2026-11-16 12:00', '2026-11-16 19:00', 14, self::TODAY];
        yield '5: chosen yesterday for tomorrow, sent after midnight' => ['2026-11-18 00:01', '2026-11-18 17:30', 1, self::TODAY];

        yield '6: later days are off' => ['2026-11-18 12:00', '2026-11-19 18:00', 0, OrderingWindow::WISH_TOO_FAR];
        yield '6: a day over the limit' => ['2026-11-18 12:00', '2026-11-20 19:00', 1, OrderingWindow::WISH_TOO_FAR];
        yield '6: over the limit and a holiday' => ['2026-11-18 12:00', '2026-11-20 19:00', 1, OrderingWindow::WISH_TOO_FAR, ['2026-11-20']];

        yield '7: holiday' => ['2026-11-18 12:00', '2026-11-19 18:00', 1, OrderingWindow::WISH_HOLIDAY, ['2026-11-19']];
        yield '7: after midnight in the service of a holiday' => ['2026-11-18 12:00', '2026-11-21 00:45', 14, OrderingWindow::WISH_HOLIDAY, ['2026-11-20']];

        yield '8: at opening time' => ['2026-11-18 12:00', '2026-11-19 17:00', 1, OrderingWindow::WISH_CLOSED];
        yield '8: a minute before the first moment' => ['2026-11-18 12:00', '2026-11-19 17:29', 1, OrderingWindow::WISH_CLOSED];

        yield '9: first moment' => ['2026-11-18 12:00', '2026-11-19 17:30', 1, self::LATER];
        yield '9: last moment' => ['2026-11-18 12:00', '2026-11-19 22:00', 1, self::LATER];
        yield '9: closed now, late' => ['2026-11-18 23:59', '2026-11-19 18:00', 1, self::LATER];
        yield '9: closed now, closing day' => ['2026-11-17 12:00', '2026-11-18 18:00', 1, self::LATER];
        yield '9: today is a holiday' => ['2026-11-18 12:00', '2026-11-19 18:00', 1, self::LATER, ['2026-11-18']];
        yield '9: first opening of the day' => ['2026-11-15 12:00', '2026-11-16 12:00', 1, self::LATER];
        yield '9: second opening of the day' => ['2026-11-15 12:00', '2026-11-16 17:30', 1, self::LATER];
        yield '9: after midnight belongs to the day before' => ['2026-11-19 12:00', '2026-11-21 02:00', 1, self::LATER];
        yield '9: after midnight on a holiday, the service is of the day before' => ['2026-11-19 12:00', '2026-11-21 00:30', 1, self::LATER, ['2026-11-21']];
        yield '9: last day of the limit' => ['2026-11-16 12:00', '2026-11-30 12:00', 14, self::LATER];

        yield '10: two weeks and a day' => ['2026-11-16 12:00', '2026-12-01 12:00', 14, OrderingWindow::WISH_TOO_FAR];
        yield '10: year 9999' => ['2026-11-16 12:00', '9999-12-31 23:59', 14, OrderingWindow::WISH_TOO_FAR];
        yield '10: off, in no service' => ['2026-11-18 12:00', '2026-11-19 12:00', 0, OrderingWindow::WISH_TOO_FAR];

        yield '11: closed hours of a holiday' => ['2026-11-18 12:00', '2026-11-19 12:00', 1, OrderingWindow::WISH_HOLIDAY, ['2026-11-19']];

        yield '12: closing day' => ['2026-11-16 12:00', '2026-11-17 18:00', 14, OrderingWindow::WISH_CLOSED];
        yield '12: between two openings' => ['2026-11-15 12:00', '2026-11-16 15:00', 1, OrderingWindow::WISH_CLOSED];
        yield '12: a minute after closing' => ['2026-11-18 12:00', '2026-11-19 22:01', 1, OrderingWindow::WISH_CLOSED];
        yield '12: today after closing' => ['2026-11-16 12:00', '2026-11-16 22:30', 14, OrderingWindow::WISH_CLOSED];
        yield '12: today between two openings' => ['2026-11-16 12:00', '2026-11-16 15:00', 14, OrderingWindow::WISH_CLOSED];
        yield '12: after the service past midnight' => ['2026-11-19 12:00', '2026-11-21 02:01', 14, OrderingWindow::WISH_CLOSED];
    }

    /**
     * @param list<string> $holidays
     */
    #[DataProvider('week')]
    public function testDecisionTable(string $now, string $wishedAt, int $preorderDays, string $expected, array $holidays = []): void
    {
        self::assertDecision($expected, self::window(self::WEEK, 30, $holidays)->decide(self::berlin($now), self::berlin($wishedAt), $preorderDays));
    }

    /**
     * One service entered as two rows, up to 24:00 and on from 00:00: the storefront shows it as one.
     *
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: string, 4?: list<string>}>
     */
    public static function splitAtMidnight(): iterable
    {
        yield 'tonight, without later days' => ['2026-11-20 20:00', '2026-11-21 00:30', 0, self::TODAY];
        yield 'its last minute' => ['2026-11-20 20:00', '2026-11-21 01:30', 0, self::TODAY];
        yield 'after it' => ['2026-11-20 20:00', '2026-11-21 01:31', 14, OrderingWindow::WISH_CLOSED];
        yield 'tomorrow is a holiday' => ['2026-11-20 20:00', '2026-11-21 00:30', 0, self::TODAY, ['2026-11-21']];
        yield 'tomorrow night, within its lead time after midnight' => ['2026-11-19 20:00', '2026-11-21 00:10', 1, self::LATER];
        yield 'after midnight' => ['2026-11-21 00:10', '2026-11-21 01:00', 0, self::TODAY];
        yield 'a holiday closes both rows' => ['2026-11-19 20:00', '2026-11-21 01:00', 2, OrderingWindow::WISH_HOLIDAY, ['2026-11-20']];
        yield 'after midnight, last night was a holiday' => ['2026-11-21 00:10', '2026-11-21 01:00', 2, OrderingWindow::WISH_HOLIDAY, ['2026-11-20']];
    }

    /**
     * @param list<string> $holidays
     */
    #[DataProvider('splitAtMidnight')]
    public function testServiceInTwoRows(string $now, string $wishedAt, int $preorderDays, string $expected, array $holidays = []): void
    {
        $hours = [[5, '18:00', '24:00'], [6, '00:00', '01:30']];

        self::assertDecision($expected, self::window($hours, 30, $holidays)->decide(self::berlin($now), self::berlin($wishedAt), $preorderDays));
    }

    public function testOpenAroundTheClock(): void
    {
        $window = self::window(array_map(static fn (int $day): array => [$day, '00:00', '24:00'], range(1, 7)));

        self::assertDecision(self::TODAY, $window->decide(self::berlin('2026-11-16 23:20'), self::berlin('2026-11-17 00:00'), 0));
        self::assertDecision(OrderingWindow::WISH_TOO_FAR, $window->decide(self::berlin('2026-11-16 23:50'), self::berlin('2026-11-17 00:30'), 0));
        self::assertDecision(self::LATER, $window->decide(self::berlin('2026-11-16 23:50'), self::berlin('2026-11-17 00:30'), 1));
    }

    public function testDayOpenFromMidnightIsNotJoinedWithTheNext(): void
    {
        $window = self::window([[1, '00:00', '24:00'], [2, '00:00', '02:00']]);

        self::assertDecision(OrderingWindow::WISH_TOO_FAR, $window->decide(self::berlin('2026-11-16 12:00'), self::berlin('2026-11-17 01:00'), 0));
    }

    public function testEarlierOfTwoServicesGivesTheReason(): void
    {
        // Friday's service is a holiday's, Saturday's is over the limit
        $window = self::window([[5, '18:00', '02:00'], [6, '00:30', '03:00']], holidays: ['2026-11-20']);

        self::assertDecision(OrderingWindow::WISH_HOLIDAY, $window->decide(self::berlin('2026-11-18 12:00'), self::berlin('2026-11-21 00:45'), 2));
    }

    public function testLeadTimeIsThatOfTheShippingMethod(): void
    {
        [$now, $wishedAt] = [self::berlin('2026-11-18 12:00'), self::berlin('2026-11-19 17:20')];

        self::assertDecision(self::LATER, self::window(self::WEEK, 15)->decide($now, $wishedAt, 1));
        self::assertDecision(OrderingWindow::WISH_CLOSED, self::window(self::WEEK, 45)->decide($now, $wishedAt, 1));
        // longer than the restaurant is open: no order for a later day is possible
        self::assertDecision(OrderingWindow::WISH_CLOSED, self::window(self::WEEK, 1440)->decide($now, self::berlin('2026-11-19 22:00'), 1));
        // shorter than the grace: up to a few minutes ago
        self::assertDecision(self::TODAY, self::window(self::WEEK, 3)->decide(self::berlin('2026-11-16 12:05'), self::berlin('2026-11-16 12:03'), 0));
        self::assertDecision(OrderingWindow::WISH_PAST, self::window(self::WEEK, 3)->decide(self::berlin('2026-11-16 12:05'), self::berlin('2026-11-16 12:02'), 0));
    }

    /**
     * Every Saturday 18:00–03:30 and every Sunday 05:00–12:00, lead time 30 minutes. The clock goes
     * from 02:00 to 03:00 on 28 March 2027 and back from 03:00 to 02:00 on 25 October 2026.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function clockChanges(): iterable
    {
        yield 'back: before' => ['2026-10-24T12:00:00+02:00', '2026-10-24T23:30:00+02:00', self::TODAY];
        yield 'back: 02:15 for the first time' => ['2026-10-24T12:00:00+02:00', '2026-10-25T02:15:00+02:00', self::TODAY];
        yield 'back: 02:15 for the second time' => ['2026-10-24T12:00:00+02:00', '2026-10-25T02:15:00+01:00', self::TODAY];
        yield 'back: closing time' => ['2026-10-24T12:00:00+02:00', '2026-10-25T03:30:00+01:00', self::TODAY];
        yield 'back: the day after counts as one' => ['2026-10-24T23:30:00+02:00', '2026-10-25T11:00:00+01:00', self::LATER];
        yield 'forward: closing time' => ['2027-03-27T12:00:00+01:00', '2027-03-28T03:30:00+02:00', self::TODAY];
        yield 'forward: 02:59 before the change is 03:59, after closing time' => ['2027-03-27T12:00:00+01:00', '2027-03-28T02:59:00+01:00', OrderingWindow::WISH_CLOSED];
        yield 'forward: the day after counts as one' => ['2027-03-27T23:30:00+01:00', '2027-03-28T11:00:00+02:00', self::LATER];
        yield 'forward: lead time in real minutes' => ['2027-03-28T01:40:00+01:00', '2027-03-28T03:10:00+02:00', self::TODAY];
        yield 'forward: too soon in real minutes' => ['2027-03-28T01:40:00+01:00', '2027-03-28T03:04:00+02:00', OrderingWindow::WISH_TOO_SOON];
    }

    #[DataProvider('clockChanges')]
    public function testClockChanges(string $now, string $wishedAt, string $expected): void
    {
        $window = self::window([[6, '18:00', '03:30'], [7, '05:00', '12:00']]);

        self::assertDecision($expected, $window->decide(new \DateTimeImmutable($now), new \DateTimeImmutable($wishedAt), 1));
    }

    public function testClosingTimeInTheHourThatComesTwice(): void
    {
        $window = self::window([[6, '18:00', '02:30']]);
        $now = new \DateTimeImmutable('2026-10-24T12:00:00+02:00');

        self::assertDecision(self::TODAY, $window->decide($now, new \DateTimeImmutable('2026-10-25T02:30:00+01:00'), 0));
        self::assertDecision(OrderingWindow::WISH_CLOSED, $window->decide($now, new \DateTimeImmutable('2026-10-25T02:31:00+01:00'), 1));
        // skipped in spring: 02:30 is 03:30 then
        $now = new \DateTimeImmutable('2027-03-27T12:00:00+01:00');
        self::assertDecision(self::TODAY, $window->decide($now, new \DateTimeImmutable('2027-03-28T03:30:00+02:00'), 0));
        self::assertDecision(OrderingWindow::WISH_CLOSED, $window->decide($now, new \DateTimeImmutable('2027-03-28T03:31:00+02:00'), 1));
    }

    public function testClosingTimeInTheHalfHourThatComesTwice(): void
    {
        // Lord Howe Island sets the clock back from 02:00 to 01:30
        $window = self::window([[6, '18:00', '01:45']], timeZone: 'Australia/Lord_Howe');
        $now = new \DateTimeImmutable('2027-04-03T12:00:00+11:00');

        self::assertDecision(self::TODAY, $window->decide($now, new \DateTimeImmutable('2027-04-04T01:45:00+10:30'), 0));
        self::assertDecision(OrderingWindow::WISH_CLOSED, $window->decide($now, new \DateTimeImmutable('2027-04-04T01:46:00+10:30'), 1));
    }

    public function testOpeningTimeInTheHourThatComesTwice(): void
    {
        $window = self::window([[7, '02:30', '12:00']]);
        $now = new \DateTimeImmutable('2026-10-24T12:00:00+02:00');

        self::assertDecision(OrderingWindow::WISH_CLOSED, $window->decide($now, new \DateTimeImmutable('2026-10-25T02:59:00+02:00'), 1));
        self::assertDecision(self::LATER, $window->decide($now, new \DateTimeImmutable('2026-10-25T02:00:00+01:00'), 1));
    }

    public function testDaysAndHoursAreThoseOfTheShop(): void
    {
        // Wednesday 23:00 in New York is Thursday 04:00 UTC and 05:00 in Berlin.
        $now = new \DateTimeImmutable('2026-11-19T04:00:00Z');
        $thursdayEvening = new \DateTimeImmutable('2026-11-20T01:00:00Z');

        self::assertDecision(self::LATER, self::window(self::WEEK, timeZone: 'America/New_York')->decide($now, $thursdayEvening, 1));
        self::assertDecision(OrderingWindow::WISH_TOO_FAR, self::window(self::WEEK, timeZone: 'America/New_York')->decide($now, $thursdayEvening, 0));
        // 02:00 on Friday in Berlin, after Thursday's service
        self::assertDecision(OrderingWindow::WISH_CLOSED, self::window(self::WEEK)->decide($now, $thursdayEvening, 1));
        // the holiday is the Thursday of the shop: 03:00 to 04:59 UTC the next day
        $holiday = self::holiday('2026-11-19 12:00');
        $window = new OrderingWindow(self::hours(self::WEEK), new HolidayCollection([$holiday]), new \DateTimeZone('America/New_York'), 30);
        self::assertDecision(OrderingWindow::WISH_HOLIDAY, $window->decide($now, $thursdayEvening, 1));
    }

    /**
     * @return iterable<string, array{string, string, int, string, string, string}>
     */
    public static function writtenValues(): iterable
    {
        yield 'delivery in 45 minutes' => ['2026-11-18T12:00:00+01:00', '2026-11-19T18:30:00+01:00', 45, '2026-11-19T18:30:00+01:00', '2026-11-19T06:00:00+01:00', '2026-11-19'];
        yield 'pickup in 15 minutes' => ['2026-11-18T12:00:00+01:00', '2026-11-19T18:30:00+01:00', 15, '2026-11-19T18:30:00+01:00', '2026-11-19T06:00:00+01:00', '2026-11-19'];
        yield 'offset of the client' => ['2026-11-18T12:00:00+01:00', '2026-11-20T04:30:00+11:00', 15, '2026-11-19T18:30:00+01:00', '2026-11-19T06:00:00+01:00', '2026-11-19'];
        yield 'after midnight: the day the guest eats' => ['2026-11-18T12:00:00+01:00', '2026-11-21T00:30:00+01:00', 30, '2026-11-21T00:30:00+01:00', '2026-11-20T06:00:00+01:00', '2026-11-21'];
        yield 'after midnight over a clock change' => ['2027-03-26T12:00:00+01:00', '2027-03-28T03:30:00+02:00', 30, '2027-03-28T03:30:00+02:00', '2027-03-27T06:00:00+01:00', '2027-03-28'];
    }

    #[DataProvider('writtenValues')]
    public function testWhatIsWritten(string $now, string $wishedAt, int $leadTime, string $expectedWish, string $expectedPrint, string $expectedDay): void
    {
        $hours = [...self::WEEK, [6, '23:00', '05:00']];
        $preorder = self::window($hours, $leadTime)->decide(new \DateTimeImmutable($now), new \DateTimeImmutable($wishedAt), 14)->preorder;

        static::assertNotNull($preorder);
        static::assertSame(['shopbite_wished_at' => $expectedWish, 'shopbite_print_at' => $expectedPrint], $preorder->customFields());
        static::assertSame($expectedDay . ' 16:00:00.000', $preorder->shippingDate());
    }

    /**
     * The table in the comment of Preorder. Times without an offset are Berlin's; the clock goes
     * forward on 28 March 2027 and back on 25 October 2026, both Sundays.
     *
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: list<array{int, string, string}>, 4: ?string, 5?: list<string>}>
     */
    public static function printTimes(): iterable
    {
        $aroundTheClock = array_map(static fn (int $day): array => [$day, '00:00', '24:00'], range(1, 7));

        yield '1: first opening of the day' => ['2026-11-15 12:00', '2026-11-16 12:00', 30, self::WEEK, '2026-11-16T06:00:00+01:00'];
        yield '1: second opening of the day' => ['2026-11-15 12:00', '2026-11-16 19:00', 30, self::WEEK, '2026-11-16T06:00:00+01:00'];
        yield '1: placed a minute before midnight' => ['2026-11-18 23:59', '2026-11-19 18:00', 30, self::WEEK, '2026-11-19T06:00:00+01:00'];
        yield '1: placed after midnight in the service of last night' => ['2026-11-20 00:10', '2026-11-21 19:00', 30, self::WEEK, '2026-11-21T06:00:00+01:00'];
        yield '1: two weeks ahead' => ['2026-11-16 12:00', '2026-11-30 12:00', 30, self::WEEK, '2026-11-30T06:00:00+01:00'];
        yield '1: lead time of six hours' => ['2026-11-18 12:00', '2026-11-19 20:00', 360, [[4, '10:00', '22:00']], '2026-11-19T06:00:00+01:00'];
        yield '1: the clock goes back that night' => ['2026-10-24 12:00', '2026-10-25 12:00', 30, [[7, '11:00', '22:00']], '2026-10-25T06:00:00+01:00'];
        yield '1: the clock goes forward that night' => ['2027-03-27 12:00', '2027-03-28 12:00', 30, [[7, '11:00', '22:00']], '2027-03-28T06:00:00+02:00'];

        yield '2: after midnight, the service of the day before' => ['2026-11-18 12:00', '2026-11-21 00:30', 30, self::WEEK, '2026-11-20T06:00:00+01:00'];
        yield '2: after midnight, hours entered as two rows' => ['2026-11-18 12:00', '2026-11-21 00:30', 30, [[5, '18:00', '24:00'], [6, '00:00', '01:30']], '2026-11-20T06:00:00+01:00'];
        yield '2: after midnight, the clock goes back' => ['2026-10-23 12:00', '2026-10-25 02:15', 30, [[6, '18:00', '03:30']], '2026-10-24T06:00:00+02:00'];

        yield '3: open from 05:00, first moment' => ['2026-11-18 12:00', '2026-11-19 05:30', 30, [[4, '05:00', '12:00']], '2026-11-19T04:00:00+01:00'];
        yield '3: a minute before both are the same' => ['2026-11-18 12:00', '2026-11-19 07:29', 30, [[4, '05:00', '12:00']], '2026-11-19T05:59:00+01:00'];
        yield '3: both are the same' => ['2026-11-18 12:00', '2026-11-19 07:30', 30, [[4, '05:00', '12:00']], '2026-11-19T06:00:00+01:00'];
        yield '1: open from 05:00, a minute later' => ['2026-11-18 12:00', '2026-11-19 07:31', 30, [[4, '05:00', '12:00']], '2026-11-19T06:00:00+01:00'];
        yield '3: open from 06:30' => ['2026-11-18 12:00', '2026-11-19 07:00', 30, [[4, '06:30', '12:00']], '2026-11-19T05:30:00+01:00'];
        yield '3: lead time of four hours' => ['2026-11-18 12:00', '2026-11-19 10:00', 240, $aroundTheClock, '2026-11-19T05:00:00+01:00'];
        yield '3: lead time of a day, the evening before' => ['2026-11-18 12:00', '2026-11-20 00:00', 1440, [[4, '00:00', '24:00']], '2026-11-18T23:00:00+01:00'];
        yield '3: after midnight, an opening of its own after a holiday' => ['2026-11-18 12:00', '2026-11-21 00:30', 30, [[5, '18:00', '23:00'], [6, '00:00', '01:30']], '2026-11-20T23:00:00+01:00', ['2026-11-20']];
        yield '3: the clock goes back, real minutes' => ['2026-10-24 12:00', '2026-10-25 03:30', 30, [[7, '00:00', '05:00']], '2026-10-25T02:00:00+01:00'];
        yield '3: the clock goes forward, real minutes' => ['2027-03-27 12:00', '2027-03-28 03:30', 30, [[7, '00:00', '05:00']], '2027-03-28T01:00:00+01:00'];

        yield '4: due before it was placed' => ['2026-11-18 23:50:20', '2026-11-19 00:30', 30, $aroundTheClock, '2026-11-18T23:50:20+01:00'];
        yield '4: due before it was placed, lead time of a day' => ['2026-11-18 23:30', '2026-11-20 00:00', 1440, [[4, '00:00', '24:00']], '2026-11-18T23:30:00+01:00'];

        yield '5: placed after midnight for the same morning' => ['2026-11-19 00:10', '2026-11-19 08:00', 30, [[4, '05:00', '12:00']], null];
        yield '5: placed after midnight for the same evening' => ['2026-11-21 00:10', '2026-11-21 18:00', 30, self::WEEK, null];
        yield '5: placed in the evening for after midnight' => ['2026-11-20 20:00', '2026-11-21 00:30', 30, self::WEEK, null];
    }

    /**
     * @param list<array{int, string, string}> $hours
     * @param list<string>                     $holidays
     */
    #[DataProvider('printTimes')]
    public function testWhenTheReceiptIsDue(string $now, string $wishedAt, int $leadTime, array $hours, ?string $expected, array $holidays = []): void
    {
        $decision = self::window($hours, $leadTime, $holidays)->decide(self::berlin($now), self::berlin($wishedAt), 14);

        static::assertNull($decision->refusal);
        static::assertSame($expected, $decision->preorder?->customFields()['shopbite_print_at'] ?? null);
    }

    public function testReceiptIsDueInTheMorningOfTheShop(): void
    {
        $window = self::window(self::WEEK, timeZone: 'America/New_York');

        // 19:00 on Thursday in New York is Friday in UTC and in Berlin
        $preorder = $window->decide(new \DateTimeImmutable('2026-11-18T17:00:00Z'), new \DateTimeImmutable('2026-11-20T00:00:00Z'), 1)->preorder;

        static::assertSame('2026-11-19T06:00:00-05:00', $preorder?->customFields()['shopbite_print_at'] ?? null);
    }

    public function testReceiptIsDueAtOnceWhenItsTimeHasPassed(): void
    {
        $now = self::berlin('2026-11-18 23:50:20');
        $preorder = self::window([[4, '00:00', '03:00']], 15)->decide($now, self::berlin('2026-11-19 00:15'), 1)->preorder;

        static::assertSame(['shopbite_wished_at' => '2026-11-19T00:15:00+01:00', 'shopbite_print_at' => '2026-11-18T23:50:20+01:00'], $preorder?->customFields());
    }

    private static function assertDecision(string $expected, WishDecision $decision): void
    {
        static::assertSame($expected, $decision->refusal ?? ($decision->preorder === null ? self::TODAY : self::LATER));
        static::assertFalse($decision->refusal !== null && $decision->preorder !== null);
    }

    private static function berlin(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Berlin'));
    }

    /**
     * @param list<array{int, string, string}> $hours
     * @param list<string>                     $holidays days in Berlin
     */
    private static function window(array $hours, int $leadTime = 30, array $holidays = [], string $timeZone = 'Europe/Berlin'): OrderingWindow
    {
        return new OrderingWindow(
            self::hours($hours),
            new HolidayCollection(array_map(static fn (string $day): HolidayEntity => self::holiday($day . ' 12:00'), $holidays)),
            new \DateTimeZone($timeZone),
            $leadTime,
        );
    }

    /**
     * @param list<array{int, string, string}> $rows
     */
    private static function hours(array $rows): BusinessHourCollection
    {
        return new BusinessHourCollection(array_map(static function (array $row): BusinessHourEntity {
            $hour = new BusinessHourEntity();
            $hour->setId(bin2hex(random_bytes(16)));
            $hour->setDayOfWeek($row[0]);
            $hour->setOpeningTime($row[1]);
            $hour->setClosingTime($row[2]);

            return $hour;
        }, $rows));
    }

    private static function holiday(string $utc): HolidayEntity
    {
        $holiday = new HolidayEntity();
        $holiday->setId(bin2hex(random_bytes(16)));
        $holiday->setStart(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
        $holiday->setEnd(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));

        return $holiday;
    }
}
