<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Guest\GuestTimes;
use ShopBite\Reservation\ReservationSettings;

/**
 * The two tables in the doc comment of GuestTimes.
 */
#[CoversClass(GuestTimes::class)]
#[UsesNamespace('ShopBite')]
class GuestTimesTest extends TestCase
{
    /** Monday 11:40-14:00 and 17:00-22:00, Tuesday closed, Wednesday to Friday 18:00-02:00. */
    private const array WEEK = [
        [1, '11:40', '14:00'],
        [1, '17:00', '22:00'],
        [3, '18:00', '02:00'],
        [4, '18:00', '02:00'],
        [5, '18:00', '02:00'],
    ];
    /** A Monday. */
    private const string NOW = '2026-11-16T10:00:00+01:00';

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: list<string>}>
     */
    public static function starts(): iterable
    {
        yield '1: past' => ['2026-11-16T09:00:00+01:00', 'tooSoon'];
        yield '1: a minute less than the notice' => ['2026-11-16T11:59:00+01:00', 'tooSoon'];
        yield '1 comes before the holiday' => ['2026-11-16T11:45:00+01:00', 'tooSoon', ['2026-11-16']];
        yield '7: exactly the notice' => ['2026-11-16T12:00:00+01:00', 'free'];
        yield '2: the last day' => ['2026-11-30T18:00:00+01:00', 'free'];
        yield '2: the day after it' => ['2026-12-02T18:00:00+01:00', 'tooFar'];
        yield '2: past midnight belongs to the last day' => ['2026-11-28T00:30:00+01:00', 'free'];
        yield '2: a closed day too far away' => ['2026-12-01T18:00:00+01:00', 'tooFar'];
        yield '3: holiday' => ['2026-11-18T19:00:00+01:00', 'holiday', ['2026-11-18']];
        yield '3: past midnight in the service of a holiday' => ['2026-11-19T00:30:00+01:00', 'holiday', ['2026-11-18']];
        yield '7: past midnight into a holiday' => ['2026-11-19T00:30:00+01:00', 'free', ['2026-11-19']];
        yield '4: closed day' => ['2026-11-17T18:00:00+01:00', 'closed'];
        yield '4: between two openings' => ['2026-11-16T15:00:00+01:00', 'closed'];
        yield '7: last arrival at noon' => ['2026-11-16T13:00:00+01:00', 'free'];
        yield '5: after the last arrival at noon' => ['2026-11-16T13:15:00+01:00', 'closed'];
        yield '7: last arrival past midnight' => ['2026-11-19T01:00:00+01:00', 'free'];
        yield '5: after the last arrival past midnight' => ['2026-11-19T01:15:00+01:00', 'closed'];
        yield '6: between two quarter hours' => ['2026-11-16T18:10:00+01:00', 'between'];
        yield '7: an opening that is no quarter hour' => ['2026-11-23T11:40:00+01:00', 'free'];
        yield '6: the opening of another day' => ['2026-11-18T18:40:00+01:00', 'between'];
        yield '7: with the offset of another place' => ['2026-11-16T17:00:00Z', 'free'];
    }

    /**
     * @param list<string> $holidays
     */
    #[DataProvider('starts')]
    public function testDecisionTable(string $startsAt, string $expected, array $holidays = []): void
    {
        $times = self::times($holidays);
        $start = new \DateTimeImmutable($startsAt);

        self::assertSame($expected, $times->at($start)->value);
        self::assertSame($expected === 'free', \in_array($start->getTimestamp(), array_map(static fn (\DateTimeImmutable $one): int => $one->getTimestamp(), $times->ofDay($times->dayOf($start))), true));
    }

    public function testTheListOfADayRunsPastMidnightUntilTheLastArrival(): void
    {
        $starts = array_map(static fn (\DateTimeImmutable $start): string => $start->format('d. H:i'), self::times()->ofDay(self::day('2026-11-18')));

        self::assertCount(29, $starts);
        self::assertSame(['18. 18:00', '18. 18:15', '19. 01:00'], [$starts[0], $starts[1], $starts[28]]);
        self::assertSame([], self::times()->ofDay(self::day('2026-11-17')));
        self::assertSame([], self::times()->ofDay(self::day('2026-12-02')));
        self::assertSame([], self::times()->ofDay(self::day('1999-01-01')));
    }

    public function testClockChanges(): void
    {
        $hours = [[6, '18:00', '03:30']];
        $back = self::times(now: '2026-10-24T10:00:00+02:00', hours: $hours)->ofDay(self::day('2026-10-24'));
        $forward = self::times(now: '2027-03-27T10:00:00+01:00', hours: $hours)->ofDay(self::day('2027-03-27'));

        // 10.5 and 8.5 real hours, less the hour of the last arrival.
        self::assertCount(4 * 9 + 2 + 1, $back);
        self::assertCount(4 * 7 + 2 + 1, $forward);
        self::assertSame(['2026-10-25T02:30:00+01:00', '2027-03-28T01:30:00+01:00'], [$back[38]->format(\DATE_ATOM), $forward[30]->format(\DATE_ATOM)]);
    }

    public function testTheNextOpenDaysLeaveOutHolidays(): void
    {
        $days = [];
        foreach (self::times(['2026-11-19'])->daysAfter(self::day('2026-11-16')) as $day => $starts) {
            $days[] = $day->format('Y-m-d') . ' ' . \count($starts);
        }

        self::assertSame(['2026-11-18 29', '2026-11-20 29', '2026-11-23 24', '2026-11-25 29', '2026-11-26 29', '2026-11-27 29', '2026-11-30 24'], $days);
    }

    /**
     * @param list<array{int, string, string}> $hours
     */
    #[DataProvider('wishes')]
    public function testAWishPastMidnightIsInTheNightOfItsDay(string $day, string $time, string $expected, array $hours = self::WEEK): void
    {
        self::assertSame($expected, self::times(hours: $hours)->moment(self::day($day), $time)->format(\DATE_ATOM));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function wishes(): iterable
    {
        yield 'in the evening' => ['2026-11-18', '19:00', '2026-11-18T19:00:00+01:00'];
        yield 'past midnight' => ['2026-11-18', '00:30', '2026-11-19T00:30:00+01:00'];
        yield 'at closing' => ['2026-11-18', '02:00', '2026-11-18T02:00:00+01:00'];
        yield 'closed day' => ['2026-11-17', '00:30', '2026-11-17T00:30:00+01:00'];

        $daily = static fn (string $opens, string $closes): array => array_map(static fn (int $day): array => [$day, $opens, $closes], range(1, 7));
        $twoRows = [...$daily('00:00', '02:00'), ...$daily('17:30', '24:00')];
        yield 'two rows: past midnight' => ['2026-11-18', '00:30', '2026-11-19T00:30:00+01:00', $twoRows];
        yield 'two rows: at midnight' => ['2026-11-18', '00:00', '2026-11-19T00:00:00+01:00', $twoRows];
        yield 'two rows: in the evening' => ['2026-11-18', '19:00', '2026-11-18T19:00:00+01:00', $twoRows];
        yield 'two rows: at closing' => ['2026-11-18', '02:00', '2026-11-18T02:00:00+01:00', $twoRows];
        yield 'around the clock' => ['2026-11-18', '00:30', '2026-11-18T00:30:00+01:00', $daily('00:00', '24:00')];
        yield 'only at night' => ['2026-11-18', '00:30', '2026-11-18T00:30:00+01:00', $daily('00:00', '02:00')];
        yield 'at night after a break at midnight' => ['2026-11-18', '00:30', '2026-11-18T00:30:00+01:00', [...$daily('00:00', '02:00'), ...$daily('17:30', '23:30')]];
        yield 'the evening before is closed' => ['2026-11-18', '00:30', '2026-11-18T00:30:00+01:00', [[3, '00:00', '02:00'], [3, '17:30', '24:00'], [4, '00:00', '02:00']]];
        yield 'breakfast' => ['2026-11-18', '06:00', '2026-11-18T06:00:00+01:00', [...$twoRows, ...$daily('06:00', '10:00')]];
    }

    /**
     * @return iterable<string, array{string, 1?: list<string>, 2?: list<int>, 3?: string}> now, holidays, days whose evening is closed, closing time
     */
    public static function nights(): iterable
    {
        yield 'an ordinary week' => ['2026-11-18T12:00:00+01:00'];
        yield 'asked past midnight' => ['2026-11-18T00:40:00+01:00'];
        yield 'a holiday' => ['2026-11-18T12:00:00+01:00', ['2026-11-20']];
        yield 'asked past midnight after a holiday' => ['2026-11-18T00:40:00+01:00', ['2026-11-17']];
        yield 'two holidays' => ['2026-11-18T12:00:00+01:00', ['2026-11-20', '2026-11-21']];
        yield 'a closed evening' => ['2026-11-18T12:00:00+01:00', [], [5]];
        yield 'a closed evening after a holiday' => ['2026-11-18T12:00:00+01:00', ['2026-11-19'], [5]];
        yield 'clocks go back' => ['2026-10-22T12:00:00+02:00', [], [], '03:30'];
        yield 'clocks go back, closing time comes twice' => ['2026-10-22T12:00:00+02:00', [], [], '02:30'];
        yield 'clocks go forward' => ['2027-03-25T12:00:00+01:00', [], [], '03:30'];
        // Closed on the Sunday itself: one row reads 02:30 of the next morning on this day, where it is 03:30.
        yield 'clocks go forward, closing time is skipped' => ['2027-03-25T12:00:00+01:00', [], [7], '02:30'];
        yield 'clocks go back after a holiday' => ['2026-10-22T12:00:00+02:00', ['2026-10-24'], [], '03:30'];
    }

    /**
     * An evening past midnight entered as one row or as two is the same evening.
     *
     * @param list<string> $holidays
     * @param list<int>    $closed
     */
    #[DataProvider('nights')]
    public function testANightInTwoRowsIsTheSameAsInOne(string $now, array $holidays = [], array $closed = [], string $closes = '02:00'): void
    {
        $one = $two = [];
        foreach (range(1, 7) as $weekday) {
            $one[] = $two[] = [$weekday, '06:00', '10:00'];
            if (!\in_array($weekday, $closed, true)) {
                $one[] = [$weekday, '17:40', $closes];
                $two[] = [$weekday % 7 + 1, '00:00', $closes];
                $two[] = [$weekday, '17:40', '24:00'];
            }
        }
        $answers = [];
        foreach ([$one, $two] as $hours) {
            $times = self::times($holidays, $now, $hours);
            $answer = [];
            for ($day = self::day(substr($now, 0, 10))->modify('-1 day'), $last = $day->modify('+6 days'); $day <= $last; $day = $day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                $answer[$date] = array_map(static fn (\DateTimeImmutable $start): string => $start->format(\DATE_ATOM), $times->ofDay($day));
                for ($minute = 0; $minute < 1440; $minute += 10) {
                    $clock = \sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
                    $wish = $times->moment($day, $clock);
                    $answer[$date . ' ' . $clock] = [$wish->format(\DATE_ATOM), $times->at($wish)->value, $times->dayOf($wish)->format('Y-m-d'), $times->holdUntil($wish)->format(\DATE_ATOM)];
                }
                // Also what no wish means, like the second 02:30.
                for ($start = $day->getTimestamp(), $end = $day->modify('+1 day')->getTimestamp(); $start < $end; $start += 600) {
                    $moment = $day->setTimestamp($start);
                    $answer[$moment->format(\DATE_ATOM)] = [$times->at($moment)->value, $times->dayOf($moment)->format('Y-m-d')];
                }
            }
            $answers[] = $answer;
        }

        self::assertSame($answers[0], $answers[1]);
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>}> now, start, end of the hold time, holidays
     */
    public static function holds(): iterable
    {
        yield 'while it is open' => ['2026-11-16T17:30:00+01:00', '2026-11-20T19:00:00+01:00', '2026-11-16T19:30:00+01:00', []];
        yield 'while it is closed' => ['2026-11-17T03:00:00+01:00', '2026-11-20T19:00:00+01:00', '2026-11-18T20:00:00+01:00', []];
        yield 'on a holiday' => ['2026-11-18T19:00:00+01:00', '2026-11-20T19:00:00+01:00', '2026-11-19T20:00:00+01:00', ['2026-11-18']];
        yield 'shortly before closing' => ['2026-11-16T21:30:00+01:00', '2026-11-20T19:00:00+01:00', '2026-11-18T19:30:00+01:00', []];
        yield 'between two openings' => ['2026-11-16T13:00:00+01:00', '2026-11-20T19:00:00+01:00', '2026-11-16T18:00:00+01:00', []];
        yield 'past midnight in the service of yesterday' => ['2026-11-19T00:30:00+01:00', '2026-11-20T19:00:00+01:00', '2026-11-19T18:30:00+01:00', []];
        yield 'the visit is near' => ['2026-11-16T17:00:00+01:00', '2026-11-16T19:00:00+01:00', '2026-11-16T18:30:00+01:00', []];
        // Open for less than half an hour until half an hour before the visit: held until it begins.
        yield 'at night for the opening' => ['2026-11-17T12:00:00+01:00', '2026-11-18T18:00:00+01:00', '2026-11-18T18:00:00+01:00', []];
        yield 'at night for the first quarter hour' => ['2026-11-17T12:00:00+01:00', '2026-11-18T18:15:00+01:00', '2026-11-18T18:15:00+01:00', []];
        yield 'at night for 45 minutes after the opening' => ['2026-11-17T12:00:00+01:00', '2026-11-18T18:45:00+01:00', '2026-11-18T18:45:00+01:00', []];
        yield 'at night for one hour after the opening' => ['2026-11-17T12:00:00+01:00', '2026-11-18T19:00:00+01:00', '2026-11-18T18:30:00+01:00', []];
        yield 'between two openings for the second one' => ['2026-11-16T14:30:00+01:00', '2026-11-16T17:15:00+01:00', '2026-11-16T17:15:00+01:00', []];
        yield 'the last 20 minutes of the first opening are not enough' => ['2026-11-16T13:40:00+01:00', '2026-11-16T17:15:00+01:00', '2026-11-16T17:15:00+01:00', []];
        yield 'the last 20 minutes of the first and 15 of the second one are' => ['2026-11-16T13:40:00+01:00', '2026-11-16T17:45:00+01:00', '2026-11-16T17:15:00+01:00', []];
        yield 'the last half hour of the first opening is' => ['2026-11-16T13:30:00+01:00', '2026-11-16T17:15:00+01:00', '2026-11-16T16:45:00+01:00', []];
        yield 'past midnight for the evening' => ['2026-11-19T01:45:00+01:00', '2026-11-19T18:30:00+01:00', '2026-11-19T18:30:00+01:00', []];
        yield 'past midnight, with half an hour left' => ['2026-11-19T01:30:00+01:00', '2026-11-19T18:30:00+01:00', '2026-11-19T18:00:00+01:00', []];
        yield 'in the evening for past midnight' => ['2026-11-18T22:00:00+01:00', '2026-11-19T00:30:00+01:00', '2026-11-19T00:00:00+01:00', []];
        yield 'a holiday in between' => ['2026-11-17T12:00:00+01:00', '2026-11-19T18:15:00+01:00', '2026-11-19T18:15:00+01:00', ['2026-11-18']];
        yield 'on a holiday whose night is open' => ['2026-11-19T19:00:00+01:00', '2026-11-20T18:15:00+01:00', '2026-11-20T18:15:00+01:00', ['2026-11-19']];
        yield 'over the clock change' => ['2027-03-28T01:30:00+01:00', '2027-04-02T19:00:00+02:00', '2027-03-29T13:10:00+02:00', []];
    }

    /**
     * @param list<string> $holidays
     */
    #[DataProvider('holds')]
    public function testHoldTimeCountsOnlyOpeningTime(string $now, string $startsAt, string $expected, array $holidays): void
    {
        // Over the clock change: open until 02:00 of the night, which is there half an hour later.
        $hours = str_starts_with($now, '2027') ? [...self::WEEK, [6, '18:00', '02:00']] : self::WEEK;

        self::assertSame($expected, self::times($holidays, $now, $hours)->holdUntil(new \DateTimeImmutable($startsAt))->format(\DATE_ATOM));
    }

    public function testAShortHoldTimeOfTheRestaurantStaysShort(): void
    {
        $hours = VisitTimeTest::hours(self::WEEK);
        $times = new GuestTimes($hours, new \DateTimeZone('Europe/Berlin'), new ReservationSettings(ReservationSettings::ONLINE, online: ['holdMinutes' => 15]), new \DateTimeImmutable('2026-11-17T12:00:00+01:00'));

        self::assertSame('2026-11-18T18:15:00+01:00', $times->holdUntil(new \DateTimeImmutable('2026-11-18T18:50:00+01:00'))->format(\DATE_ATOM));
        self::assertSame('2026-11-18T18:15:00+01:00', $times->holdUntil(new \DateTimeImmutable('2026-11-18T18:15:00+01:00'))->format(\DATE_ATOM));
    }

    public function testHoursThatOverlapCountOnce(): void
    {
        $times = self::times(now: '2026-11-16T17:00:00+01:00', hours: [[1, '18:00', '20:00'], [1, '17:00', '19:00'], [3, '18:00', '22:00']]);

        self::assertSame('2026-11-16T19:00:00+01:00', $times->holdUntil(new \DateTimeImmutable('2026-11-20T19:00:00+01:00'))->format(\DATE_ATOM));
    }

    /**
     * @param list<string>                     $holidays
     * @param list<array{int, string, string}> $hours
     */
    private static function times(array $holidays = [], string $now = self::NOW, array $hours = self::WEEK): GuestTimes
    {
        return new GuestTimes(VisitTimeTest::hours($hours, $holidays), new \DateTimeZone('Europe/Berlin'), new ReservationSettings(ReservationSettings::ONLINE, online: ['daysAhead' => 14]), new \DateTimeImmutable($now));
    }

    private static function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('Europe/Berlin'));
    }
}
