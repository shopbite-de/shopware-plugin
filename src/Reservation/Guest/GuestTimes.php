<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest;

use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationSettings;
use ShopBite\Reservation\VisitTime;

/**
 * When guests can ask for a table online, and until when their request holds it. The list of a day
 * and the check of a request both ask at(), so they cannot disagree. Change the table first, then
 * GuestTimesTest, then the code.
 *
 * First match, top down:
 *
 * | # | the start                                                             | at()     |
 * | - | --------------------------------------------------------------------- | -------- |
 * | 1 | sooner than the minimum notice, or past                               | TooSoon  |
 * | 2 | its day is more than `daysAhead` days after today                     | TooFar   |
 * | 3 | on a holiday, or in a service that began on one (VisitTime)           | Holiday  |
 * | 4 | in no service (VisitTime)                                             | Closed   |
 * | 5 | later than `lastArrivalMinutes` before its service closes             | Closed   |
 * | 6 | neither an opening nor a quarter hour of the clock                    | Between  |
 * | 7 | else                                                                  | Offered  |
 *
 * Hold time: a request holds its table for `holdMinutes` of opening time, because nobody answers
 * while it is closed, and until half an hour before the visit at the latest, so that the guest still
 * learns that nobody has answered. If the restaurant is open for less than half an hour until then,
 * the table is held until the visit begins: a request must not expire before anybody could see it.
 *
 * | the request comes                    | the time runs                                              |
 * | ------------------------------------ | ---------------------------------------------------------- |
 * | while it is open                     | from now on                                                |
 * | while it is closed, or on a holiday  | from the next opening on, holidays left out                |
 * | shortly before closing               | goes on at the next opening                                |
 * | and the visit begins before the time is over | until half an hour before the visit                |
 * | at night, the visit is in the first hour after the opening | until the visit begins; from one hour after the opening on until half an hour before it |
 * | between two openings                 | the same with the second one                               |
 * | shortly before closing, for the start of the next opening | the minutes before closing count as well |
 */
final readonly class GuestTimes
{
    private const int LAST_ANSWER_MINUTES = 30;
    /** So long the restaurant has to be open before a request can expire because of the visit. */
    private const int MINUTES_TO_SEE_IT = 30;

    private \DateTimeImmutable $now;

    private \DateTimeImmutable $today;

    /**
     * @param OpeningHours $hours with the holidays from now on
     */
    public function __construct(private OpeningHours $hours, private \DateTimeZone $timeZone, private ReservationSettings $settings, \DateTimeImmutable $now)
    {
        $this->now = $now->setTimezone($timeZone);
        $this->today = $this->now->setTime(0, 0);
    }

    /**
     * The latest moment to which a request that waits from now on can hold its table.
     */
    public function latestHold(\DateTimeImmutable $startsAt): \DateTimeImmutable
    {
        $latest = VisitTime::after($startsAt, -self::LAST_ANSWER_MINUTES);
        $open = 0;
        foreach ($this->openFromNow($latest) as [$opens, $closes]) {
            $open += max(0, min($closes, $latest)->getTimestamp() - $opens->getTimestamp());
        }

        return $open < 60 * self::MINUTES_TO_SEE_IT ? $startsAt : $latest;
    }

    public function at(\DateTimeImmutable $startsAt): GuestTime
    {
        if ($startsAt < VisitTime::after($this->now, $this->settings->minimumNoticeMinutes())) {
            return GuestTime::TooSoon;
        }
        $isOnHoliday = false;
        $day = $startsAt->setTimezone($this->timeZone)->setTime(0, 0);
        $closes = null;

        try {
            [$day, $closes] = VisitTime::serviceOf($this->hours, $this->timeZone, $startsAt);
        } catch (ReservationRefused $refused) {
            $isOnHoliday = $refused->errorCode === ReservationRefused::HOLIDAY;
        }

        return match (true) {
            $day->format('Y-m-d') > $this->lastDay()->format('Y-m-d') => GuestTime::TooFar,
            $isOnHoliday => GuestTime::Holiday,
            $closes === null, $startsAt > VisitTime::after($closes, -$this->settings->lastArrivalMinutes()) => GuestTime::Closed,
            $startsAt->getTimestamp() % 900 !== 0 && !$this->isOpening($day, $startsAt) => GuestTime::Between,
            default => GuestTime::Offered,
        };
    }

    /**
     * The day whose service the moment belongs to, else its day in the calendar.
     */
    public function dayOf(\DateTimeImmutable $startsAt): \DateTimeImmutable
    {
        try {
            return VisitTime::serviceOf($this->hours, $this->timeZone, $startsAt)[0];
        } catch (ReservationRefused) {
            return $startsAt->setTimezone($this->timeZone)->setTime(0, 0);
        }
    }

    /**
     * Each start of a day that guests can ask for, in order. One after midnight is in the list of
     * the day whose service it belongs to.
     *
     * @return list<\DateTimeImmutable>
     */
    public function ofDay(\DateTimeImmutable $day): array
    {
        if ($day < $this->today->modify('-1 day') || $day > $this->lastDay()) {
            return [];
        }

        return array_values(array_filter(
            VisitTime::starts($this->hours, $day),
            fn (\DateTimeImmutable $start): bool => $this->at($start) === GuestTime::Offered && $this->dayOf($start)->format('Y-m-d') === $day->format('Y-m-d'),
        ));
    }

    /**
     * The next days with a time that guests can ask for.
     *
     * @return iterable<\DateTimeImmutable, list<\DateTimeImmutable>> day => its starts
     */
    public function daysAfter(\DateTimeImmutable $day): iterable
    {
        for ($next = max($day, $this->today->modify('-1 day'))->modify('+1 day'); $next <= $this->lastDay(); $next = $next->modify('+1 day')) {
            $starts = $this->hours->isHoliday($next) ? [] : $this->ofDay($next);
            if ($starts !== []) {
                yield $next => $starts;
            }
        }
    }

    /**
     * The moment a guest means with a day and a time: 00:30 of a Friday that is open until two is
     * in the night that follows, as in the list of that day. Only a day that opens at midnight
     * itself (OpeningHours::ownServices()) has its own 00:30.
     *
     * @param string $time H:i
     */
    public function moment(\DateTimeImmutable $day, string $time): \DateTimeImmutable
    {
        [$hours, $minutes] = array_map(\intval(...), explode(':', $time));
        $sameDay = $day->setTime($hours, $minutes);
        $nextDay = $day->modify('+1 day')->setTime($hours, $minutes);

        return !$this->isInServiceOf($day, $sameDay) && $this->isInServiceOf($day, $nextDay) ? $nextDay : $sameDay;
    }

    public function holdUntil(\DateTimeImmutable $startsAt): \DateTimeImmutable
    {
        $beforeVisit = VisitTime::after($startsAt, -self::LAST_ANSWER_MINUTES);
        $left = 60 * $this->settings->holdMinutes();
        foreach ($this->openFromNow($beforeVisit) as [$opens, $closes]) {
            $seconds = $closes->getTimestamp() - $opens->getTimestamp();
            if ($seconds >= $left) {
                $end = $opens->setTimestamp($opens->getTimestamp() + $left);

                return $end <= $beforeVisit ? $end : $this->latestHold($startsAt);
            }
            $left -= $seconds;
        }

        return $this->latestHold($startsAt);
    }

    /**
     * When it is open from now on, without holidays. What overlaps, or runs on into the next day,
     * counts once.
     *
     * @return iterable<array{\DateTimeImmutable, \DateTimeImmutable}> in order; the last ones can close, or lie, after $until
     */
    private function openFromNow(\DateTimeImmutable $until): iterable
    {
        $from = $this->now;
        for ($day = $this->today->modify('-1 day'); $day <= $until; $day = $day->modify('+1 day')) {
            if ($this->hours->isHoliday($day)) {
                continue;
            }
            $services = $this->hours->ownServices($day);
            usort($services, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
            foreach ($services as [$opens, $closes]) {
                if ($closes > $from) {
                    yield [max($opens, $from), $closes];
                    $from = $closes;
                }
            }
        }
    }

    private function lastDay(): \DateTimeImmutable
    {
        return $this->today->modify('+' . $this->settings->daysAhead() . ' days');
    }

    private function isOpening(\DateTimeImmutable $day, \DateTimeImmutable $startsAt): bool
    {
        return array_any($this->hours->ownServices($day), static fn (array $service): bool => $service[0]->getTimestamp() === $startsAt->getTimestamp());
    }

    private function isInServiceOf(\DateTimeImmutable $day, \DateTimeImmutable $moment): bool
    {
        return array_any($this->hours->ownServices($day), static fn (array $service): bool => $service[0] <= $moment && $moment < $service[1]);
    }
}
