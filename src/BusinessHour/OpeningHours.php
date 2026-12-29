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
 * - A row up to 24:00 goes on in one that opens at 00:00 the next day (services()).
 * - Opening hours are what the clock on the wall shows. A closing time that comes twice when the
 *   clock is set back is the second one (services()), an opening time the first; one that is
 *   skipped is as much later.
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
     * The openings of a day as a guest sees them: one up to 24:00 lasts as long
     * as the one that goes on from 00:00 on the next day.
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}>
     */
    public function services(\DateTimeImmutable $day): array
    {
        $midnight = $day->modify('+1 day')->setTime(0, 0);
        $services = [];
        foreach ($this->intervals($day) as [$opens, $closes]) {
            if ($closes->getTimestamp() === $midnight->getTimestamp() && $opens > $day->setTime(0, 0)) {
                foreach ($this->intervals($midnight) as [$nextOpens, $nextCloses]) {
                    if ($nextOpens->getTimestamp() === $midnight->getTimestamp() && $nextCloses->format('Y-m-d') === $midnight->format('Y-m-d')) {
                        $closes = max($closes, $nextCloses);
                    }
                }
            }
            $services[] = [$opens, self::secondPass($closes)];
        }

        return $services;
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
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}>
     */
    public function intervals(\DateTimeImmutable $day): array
    {
        $dayOfWeek = (int) $day->format('N');
        $intervals = [];
        foreach ($this->businessHours as $businessHour) {
            if ($businessHour->getDayOfWeek() !== $dayOfWeek) {
                continue;
            }
            $start = $this->at($day, $businessHour->getOpeningTime());
            $end = $this->at($day, $businessHour->getClosingTime());
            if ($start === null || $end === null) {
                continue;
            }
            if ($end <= $start) {
                $end = $end->modify('+1 day');
            }
            $intervals[] = [$start, $end];
        }

        return $intervals;
    }

    private function at(\DateTimeImmutable $day, string $time): ?\DateTimeImmutable
    {
        if (preg_match(self::TIME_PATTERN, $time, $match) !== 1) {
            return null;
        }
        $hours = (int) $match[1];
        $minutes = (int) $match[2];
        if ($minutes > 59 || $hours > 24 || ($hours === 24 && $minutes > 0)) {
            return null;
        }

        return $day->setTime($hours, $minutes);
    }
}
