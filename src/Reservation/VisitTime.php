<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use ShopBite\BusinessHour\OpeningHours;

/**
 * Whether guests can come at a moment, and to which day the visit belongs. The day is the one its
 * service opened, as for orders: 00:30 in Friday's 18:00–02:00 is Friday's, and so it is when the
 * hours are entered as two rows (18:00–24:00 and 00:00–02:00 the next day).
 *
 * First match, top down:
 *
 * | # | the start                                                  | decision              |
 * | - | ---------------------------------------------------------- | --------------------- |
 * | 1 | the visit would be over by now                             | OVER                  |
 * | 2 | more than MAX_DAYS_AHEAD days ahead                        | TOO_FAR               |
 * | 3 | in a service, from opening until before closing, whose day is no holiday | accepted, that day |
 * | 4 | only in services of a holiday                              | HOLIDAY               |
 * | 5 | in no service, on a holiday                                | HOLIDAY               |
 * | 6 | else                                                       | CLOSED                |
 *
 * - The visit itself may last beyond closing time: when to stop taking guests is up to the staff.
 * - Row 1 is not "in the past": the staff also enters guests who are already there.
 * - A holiday closes the services that begin on it, to their end after midnight. One that began the
 *   day before still runs into it.
 * - The length of a visit is real minutes, opening hours are what the clock on the wall shows.
 */
final readonly class VisitTime
{
    public const int MAX_DAYS_AHEAD = 366;

    /**
     * The day (Y-m-d) the visit belongs to.
     *
     * @throws ReservationRefused when guests cannot come then
     */
    public static function dayOf(OpeningHours $hours, \DateTimeZone $timeZone, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, \DateTimeImmutable $now): string
    {
        if ($endsAt <= $now) {
            throw new ReservationRefused(ReservationRefused::OVER);
        }
        if ($startsAt->getTimestamp() - $now->getTimestamp() > 86400 * self::MAX_DAYS_AHEAD) {
            throw new ReservationRefused(ReservationRefused::TOO_FAR);
        }

        $day = $startsAt->setTimezone($timeZone)->setTime(0, 0);
        $isInHolidayService = false;
        foreach ([$day->modify('-1 day'), $day] as $serviceDay) {
            foreach ($hours->services($serviceDay) as [$opens, $closes]) {
                if ($startsAt < $opens || $startsAt >= $closes) {
                    continue;
                }
                if (!$hours->isHoliday($serviceDay)) {
                    return $serviceDay->format('Y-m-d');
                }
                $isInHolidayService = true;
            }
        }

        throw new ReservationRefused($isInHolidayService || $hours->isHoliday($day) ? ReservationRefused::HOLIDAY : ReservationRefused::CLOSED);
    }
}
