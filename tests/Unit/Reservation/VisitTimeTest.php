<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\BusinessHourEntity;
use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Holiday\HolidayCollection;
use ShopBite\Holiday\HolidayEntity;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\VisitTime;

#[CoversClass(VisitTime::class)]
#[UsesClass(OpeningHours::class)]
#[UsesClass(ReservationRefused::class)]
class VisitTimeTest extends TestCase
{
    /** Monday 11:30–14:00 and 17:00–22:00, Tuesday closed, Friday 18:00–02:00, Saturday 17:00–24:00, Sunday 00:00–01:30. */
    private const array WEEK = [
        [1, '11:30', '14:00'],
        [1, '17:00', '22:00'],
        [5, '18:00', '02:00'],
        [6, '17:00', '24:00'],
        [7, '00:00', '01:30'],
    ];

    /**
     * 2026-11-16 is a Monday.
     *
     * @return iterable<string, array{0: string, 1: string, 2?: list<string>}>
     */
    public static function visits(): iterable
    {
        yield 'at opening' => ['2026-11-16T11:30:00+01:00', '2026-11-16'];
        yield 'before opening' => ['2026-11-16T11:29:00+01:00', ReservationRefused::CLOSED];
        yield 'last minute' => ['2026-11-16T13:59:00+01:00', '2026-11-16'];
        yield 'at closing' => ['2026-11-16T14:00:00+01:00', ReservationRefused::CLOSED];
        yield 'between two services' => ['2026-11-16T15:00:00+01:00', ReservationRefused::CLOSED];
        yield 'closed day' => ['2026-11-17T18:00:00+01:00', ReservationRefused::CLOSED];
        yield 'offset of another place' => ['2026-11-16T17:00:00Z', '2026-11-16'];

        yield 'past midnight belongs to the evening' => ['2026-11-21T00:30:00+01:00', '2026-11-20'];
        yield 'at closing past midnight' => ['2026-11-21T02:00:00+01:00', ReservationRefused::CLOSED];
        yield 'past midnight in two rows' => ['2026-11-22T01:00:00+01:00', '2026-11-21'];
        yield 'at closing past midnight in two rows' => ['2026-11-22T01:30:00+01:00', ReservationRefused::CLOSED];

        yield 'holiday' => ['2026-11-16T18:00:00+01:00', ReservationRefused::HOLIDAY, ['2026-11-16']];
        yield 'closed hours of a holiday' => ['2026-11-16T15:00:00+01:00', ReservationRefused::HOLIDAY, ['2026-11-16']];
        yield 'past midnight in the service of a holiday' => ['2026-11-21T00:30:00+01:00', ReservationRefused::HOLIDAY, ['2026-11-20']];
        yield 'past midnight into a holiday' => ['2026-11-21T00:30:00+01:00', '2026-11-20', ['2026-11-21']];
        yield 'the day after a holiday' => ['2026-11-21T18:00:00+01:00', '2026-11-21', ['2026-11-20']];
        yield 'past midnight in two rows in the service of a holiday' => ['2026-11-22T01:00:00+01:00', ReservationRefused::HOLIDAY, ['2026-11-21']];
        yield 'past midnight in two rows into a holiday' => ['2026-11-22T01:00:00+01:00', '2026-11-21', ['2026-11-22']];

        yield 'guests who are already there' => ['2026-11-16T11:45:00+01:00', '2026-11-16'];
        yield 'a year ahead' => ['2027-11-15T18:00:00+01:00', '2027-11-15'];
        yield 'more than a year ahead' => ['2027-11-22T18:00:00+01:00', ReservationRefused::TOO_FAR];
    }

    /**
     * @param list<string> $holidays
     */
    #[DataProvider('visits')]
    public function testDecisionTable(string $startsAt, string $expected, array $holidays = []): void
    {
        self::assertSame($expected, self::dayOf(self::WEEK, $startsAt, '2026-11-16T12:00:00+01:00', $holidays));
    }

    public function testVisitThatIsOver(): void
    {
        self::assertSame('2026-11-16', self::dayOf(self::WEEK, '2026-11-16T12:00:00+01:00', '2026-11-16T13:59:59+01:00'));
        self::assertSame(ReservationRefused::OVER, self::dayOf(self::WEEK, '2026-11-16T12:00:00+01:00', '2026-11-16T14:00:00+01:00'));
    }

    /**
     * Open 18:00–03:30, so every service runs over the change. Clocks go back on 2026-10-25 at
     * 03:00 and forward on 2027-03-28 at 02:00.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function clockChanges(): iterable
    {
        yield 'back: 02:15 for the first time' => ['2026-10-25T02:15:00+02:00', '2026-10-24'];
        yield 'back: 02:15 for the second time' => ['2026-10-25T02:15:00+01:00', '2026-10-24'];
        yield 'back: before closing' => ['2026-10-25T03:29:00+01:00', '2026-10-24'];
        yield 'back: at closing' => ['2026-10-25T03:30:00+01:00', ReservationRefused::CLOSED];
        yield 'back: that evening' => ['2026-10-25T18:00:00+01:00', '2026-10-25'];
        yield 'back: that evening with the old offset is 17:00' => ['2026-10-25T18:00:00+02:00', ReservationRefused::CLOSED];
        yield 'forward: 03:15 comes right after 01:59' => ['2027-03-28T02:15:00+01:00', '2027-03-27'];
        yield 'forward: at closing' => ['2027-03-28T03:30:00+02:00', ReservationRefused::CLOSED];
        yield 'forward: that evening' => ['2027-03-28T18:00:00+02:00', '2027-03-28'];
        yield 'forward: that evening with the old offset is 19:00' => ['2027-03-28T18:00:00+01:00', '2027-03-28'];
    }

    #[DataProvider('clockChanges')]
    public function testClockChanges(string $startsAt, string $expected): void
    {
        $hours = array_map(static fn (int $day): array => [$day, '18:00', '03:30'], range(1, 7));

        self::assertSame($expected, self::dayOf($hours, $startsAt, '2026-10-20T12:00:00+02:00'));
    }

    public function testClosingTimeThatComesTwiceIsTheSecondOne(): void
    {
        self::assertSame('2026-10-24', self::dayOf([[6, '18:00', '02:30']], '2026-10-25T02:15:00+01:00', '2026-10-20T12:00:00+02:00'));
    }

    public function testUnreadableHoursAreClosed(): void
    {
        foreach ([['abc', '22:00'], ['17:00', '25:00'], ['17:00', ''], ['24:30', '23:00']] as [$opens, $closes]) {
            self::assertSame(ReservationRefused::CLOSED, self::dayOf([[1, $opens, $closes]], '2026-11-16T18:00:00+01:00', '2026-11-16T12:00:00+01:00'));
        }
        self::assertSame(ReservationRefused::CLOSED, self::dayOf([], '2026-11-16T18:00:00+01:00', '2026-11-16T12:00:00+01:00'));
        // One unreadable row does not close the others.
        self::assertSame('2026-11-16', self::dayOf([[1, 'abc', '22:00'], [1, '17:00', '22:00']], '2026-11-16T18:00:00+01:00', '2026-11-16T12:00:00+01:00'));
    }

    public function testOpenAroundTheClock(): void
    {
        $hours = array_map(static fn (int $day): array => [$day, '00:00', '24:00'], range(1, 7));

        self::assertSame('2026-11-17', self::dayOf($hours, '2026-11-17T00:00:00+01:00', '2026-11-16T12:00:00+01:00'));
        self::assertSame('2026-11-17', self::dayOf($hours, '2026-11-17T23:59:00+01:00', '2026-11-16T12:00:00+01:00'));
    }

    public function testARowFromMidnightIsADayOfItsOwnUnlessTheEveningBeforeRunsIntoIt(): void
    {
        $sunday = static fn (array ...$saturday): string => self::dayOf([[7, '00:00', '02:00'], ...$saturday], '2026-11-22T01:00:00+01:00', '2026-11-16T12:00:00+01:00');

        self::assertSame('2026-11-22', $sunday(), 'no evening before');
        self::assertSame('2026-11-22', $sunday([6, '17:00', '23:30']), 'a break before midnight');
        self::assertSame('2026-11-22', $sunday([6, '00:00', '24:00']), 'the day before is open around the clock');
        self::assertSame('2026-11-21', $sunday([6, '17:00', '24:00']), 'without a break');
    }

    /**
     * The day, or the code of the refusal, for a visit of two hours in Berlin.
     *
     * @param list<array{int, string, string}> $hours
     * @param list<string>                     $holidays days
     */
    private static function dayOf(array $hours, string $startsAt, string $now, array $holidays = []): string
    {
        $berlin = new \DateTimeZone('Europe/Berlin');
        $start = new \DateTimeImmutable($startsAt);
        $openingHours = self::hours($hours, $holidays);

        try {
            return VisitTime::dayOf($openingHours, $berlin, $start, $start->setTimestamp($start->getTimestamp() + 7200), new \DateTimeImmutable($now));
        } catch (ReservationRefused $refused) {
            return $refused->errorCode;
        }
    }

    /**
     * Opening hours in Berlin.
     *
     * @param list<array{int, string, string}> $hours
     * @param list<string>                     $holidays days
     */
    public static function hours(array $hours, array $holidays = []): OpeningHours
    {
        return new OpeningHours(
            new BusinessHourCollection(array_map(static function (array $row): BusinessHourEntity {
                $hour = new BusinessHourEntity();
                $hour->setId(bin2hex(random_bytes(16)));
                $hour->setDayOfWeek($row[0]);
                $hour->setOpeningTime($row[1]);
                $hour->setClosingTime($row[2]);

                return $hour;
            }, $hours)),
            new HolidayCollection(array_map(static function (string $day): HolidayEntity {
                $holiday = new HolidayEntity();
                $holiday->setId(bin2hex(random_bytes(16)));
                $holiday->setStart(new \DateTimeImmutable($day . 'T12:00:00Z'));
                $holiday->setEnd(new \DateTimeImmutable($day . 'T12:00:00Z'));

                return $holiday;
            }, $holidays)),
            new \DateTimeZone('Europe/Berlin'),
        );
    }
}
