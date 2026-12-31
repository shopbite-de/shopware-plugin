<?php

declare(strict_types=1);

namespace ShopBite\BusinessHour;

use ShopBite\Holiday\HolidayCollection;

/**
 * Reads the opening hours and holidays of a sales channel in its time zone: the one place that
 * knows how a row becomes a service. Orders (OrderingWindow) and table reservations
 * (Reservation\VisitTime) ask it and add their own rules about now, lead times and arrivals.
 *
 * Every day passed in is midnight in the shop's time zone.
 *
 * - A row that closes at or before its opening time runs into the next day.
 * - A row up to 24:00 goes on in one that opens at 00:00 the next day, which is then no opening
 *   of the next day (ownServices()).
 * - Opening hours are what the clock on the wall shows. A closing time that comes twice when the
 *   clock is set back is the second one, an opening time the first; one that is skipped is as much
 *   later. That is a matter of the day the time is on: hours that open on the Sunday of a clock
 *   change and close at 02:30 close at 02:30 on Monday. A row with no time left in it (02:00-03:00
 *   when that hour is skipped) is left out.
 */
final readonly class OpeningHours
{
    public const string DEFAULT_TIME_ZONE = 'Europe/Berlin';

    private const string TIME_PATTERN = '/^(\d{2}):(\d{2})$/';

    public function __construct(
        private BusinessHourCollection $businessHours,
        private HolidayCollection $holidays,
        private \DateTimeZone $timeZone,
    ) {
    }

    /**
     * The time zone of a sales channel from its `businessTimeZone` (Shopware 6.7.13+), else
     * Europe/Berlin.
     */
    public static function timeZone(mixed $businessTimeZone): \DateTimeZone
    {
        try {
            return new \DateTimeZone(\is_string($businessTimeZone) && $businessTimeZone !== '' ? $businessTimeZone : self::DEFAULT_TIME_ZONE);
        } catch (\Exception) {
            return new \DateTimeZone(self::DEFAULT_TIME_ZONE);
        }
    }

    /**
     * The openings of a day, one up to 24:00 as long as the row that goes on from 00:00 on the next
     * day. That row is also in the list of its own day, so everybody else asks ownServices().
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}>
     */
    private function services(\DateTimeImmutable $day): array
    {
        $midnight = $day->modify('+1 day')->setTime(0, 0);
        $services = [];
        foreach ($this->intervals($day) as [$opens, $closes]) {
            if (self::runsUpTo($midnight, [$opens, $closes], $day)) {
                foreach ($this->intervals($midnight) as $next) {
                    if (self::continues($midnight, $next)) {
                        $closes = max($closes, $next[1]);
                    }
                }
            }
            $services[] = [$opens, self::secondPass($closes)];
        }

        return $services;
    }

    /**
     * The openings of a day as a guest sees them, without a row from 00:00 in which only the evening
     * before goes on, also when that evening is a holiday. So a night is the same whether it is
     * entered as one row (18:00-02:00) or as two (18:00-24:00 and 00:00-02:00 the next day).
     *
     * | the row of this day | the day before                              | an opening of this day |
     * | ------------------- | ------------------------------------------- | ---------------------- |
     * | from 00:00          | has a row to 24:00 that began after 00:00   | no                     |
     * | from 00:00          | is closed, or closes before 24:00           | yes                    |
     * | from 00:00          | is open from 00:00 to 24:00                 | yes                    |
     * | 00:00 to 24:00      | any                                         | yes                    |
     * | later than 00:00    | any                                         | yes                    |
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}>
     */
    public function ownServices(\DateTimeImmutable $day): array
    {
        $midnight = $day->setTime(0, 0);
        $yesterday = $midnight->modify('-1 day');
        $goesOn = array_any($this->intervals($yesterday), static fn (array $row): bool => self::runsUpTo($midnight, $row, $yesterday));

        return array_values(array_filter(
            $this->services($day),
            static fn (array $service): bool => !$goesOn || !self::continues($midnight, $service),
        ));
    }

    /**
     * @param array{\DateTimeImmutable, \DateTimeImmutable} $row of the day
     */
    private static function runsUpTo(\DateTimeImmutable $midnight, array $row, \DateTimeImmutable $day): bool
    {
        return $row[1]->getTimestamp() === $midnight->getTimestamp() && $row[0] > $day->setTime(0, 0);
    }

    /**
     * Whether the evening before can go on in this row: from midnight on, but not all day long.
     *
     * @param array{\DateTimeImmutable, \DateTimeImmutable} $row
     */
    private static function continues(\DateTimeImmutable $midnight, array $row): bool
    {
        return $row[0]->getTimestamp() === $midnight->getTimestamp() && $row[1]->format('Y-m-d') === $midnight->format('Y-m-d');
    }

    /**
     * The same time on the clock an hour (or half an hour) later, when the clock is set back.
     */
    private static function secondPass(\DateTimeImmutable $time): \DateTimeImmutable
    {
        foreach ([3600, 1800] as $seconds) {
            $again = $time->setTimestamp($time->getTimestamp() + $seconds);
            if ($again->format('Y-m-d H:i') === $time->format('Y-m-d H:i')) {
                return $again;
            }
        }

        return $time;
    }

    /**
     * Whole days: the dates of start and end in the shop's time zone.
     */
    public function isHoliday(\DateTimeImmutable $day): bool
    {
        $date = $day->format('Y-m-d');
        foreach ($this->holidays as $holiday) {
            $start = \DateTimeImmutable::createFromInterface($holiday->getStart())->setTimezone($this->timeZone)->format('Y-m-d');
            $end = \DateTimeImmutable::createFromInterface($holiday->getEnd())->setTimezone($this->timeZone)->format('Y-m-d');
            if ($start <= $date && $date <= $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rows of a day, each to its closing time, also after midnight. Unreadable rows are left out.
     * Whether a row runs past midnight is read from its times, not from the moments they are on this
     * day, and its closing time is looked up on the day it closes: a clock change moves neither.
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}>
     */
    private function intervals(\DateTimeImmutable $day): array
    {
        $dayOfWeek = (int) $day->format('N');
        $intervals = [];
        foreach ($this->businessHours as $businessHour) {
            if ($businessHour->getDayOfWeek() !== $dayOfWeek) {
                continue;
            }
            $opens = self::minutes($businessHour->getOpeningTime());
            $closes = self::minutes($businessHour->getClosingTime());
            if ($opens === null || $closes === null) {
                continue;
            }
            $start = $day->setTime(0, $opens);
            $end = ($closes <= $opens ? $day->modify('+1 day') : $day)->setTime(0, $closes);
            if ($start < $end) {
                $intervals[] = [$start, $end];
            }
        }

        return $intervals;
    }

    /**
     * Minutes since midnight on the clock, up to 24:00.
     */
    private static function minutes(string $time): ?int
    {
        if (preg_match(self::TIME_PATTERN, $time, $match) !== 1) {
            return null;
        }
        $hours = (int) $match[1];
        $minutes = (int) $match[2];
        if ($minutes > 59 || $hours > 24 || ($hours === 24 && $minutes > 0)) {
            return null;
        }

        return 60 * $hours + $minutes;
    }
}
