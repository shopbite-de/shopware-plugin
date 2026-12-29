<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Ordering;

use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\Holiday\HolidayCollection;

/**
 * Whether an order can be placed now, by the rule of the storefront's delivery
 * time selection: not on a holiday (whole days in the shop's time zone), and
 * only while a service interval of today ends no earlier than now plus the
 * delivery time. An order before opening is for later today and allowed.
 *
 * Unlike the storefront, intervals that close at or after midnight
 * (closing time <= opening time, e.g. 18:00–02:00) run into the next day.
 * A few minutes of grace cover the time a customer spends in the checkout.
 *
 * With a wished moment (`shopbiteWishedAt`) decide() is asked instead, and now
 * only says what is past, what is today and what is too soon. The day of a
 * moment is the day its service opened: 00:30 in Friday's 18:00–02:00 is
 * Friday's. A service up to 24:00 goes on in one that opens at 00:00 the next
 * day, as the storefront joins them, unless it opened at 00:00 itself. First
 * match, top down:
 *
 * | # | wished moment                                   | decision                      |
 * | - | ----------------------------------------------- | ----------------------------- |
 * | 0 | ordering is paused (asked by the validator)     | PAUSED, whatever is wished    |
 * | 1 | not ISO 8601 with an offset (validator)         | WISH_UNREADABLE               |
 * | 2 | before now                                      | WISH_PAST                     |
 * |   | **in a service of today, or of last night**     |                               |
 * | 3 | that day or today is a holiday                  | WISH_HOLIDAY                  |
 * | 4 | before now + lead time − GRACE_MINUTES          | WISH_TOO_SOON                 |
 * | 5 | else, up to closing time                        | order of today, nothing kept  |
 * |   | **in a service of a later day**                 |                               |
 * | 6 | more than `preorderDays` days ahead (0 = off)   | WISH_TOO_FAR                  |
 * | 7 | that day is a holiday                           | WISH_HOLIDAY                  |
 * | 8 | before opening + lead time                      | WISH_CLOSED                   |
 * | 9 | else, up to closing time, open now or not       | Preorder                      |
 * |   | **in no service**, by its calendar day          |                               |
 * | 10 | more than `preorderDays` days ahead            | WISH_TOO_FAR                  |
 * | 11 | a holiday                                      | WISH_HOLIDAY                  |
 * | 12 | else                                           | WISH_CLOSED                   |
 *
 * - A moment in two services is accepted when one of them takes it, else the
 *   earlier one gives the reason.
 * - A holiday closes the opening hours that begin on it, to their end after
 *   midnight. Hours entered as two rows (18:00–24:00 and 00:00–01:30 the next
 *   day) are closed only up to midnight: the second row begins the day after.
 *   Hours that began the day before still run into it, but only for orders
 *   placed before midnight: on a holiday nothing is taken for today (3), as without a
 *   wished moment.
 * - Row 2 leaves the grace to a lead time below GRACE_MINUTES: such an order
 *   may be wished for up to a few minutes ago.
 * - Today starts at opening time, a later day at opening plus lead time: the
 *   kitchen starts when it opens, nobody has seen the order before.
 * - The grace is only for today, where the first possible time moves on while
 *   the guest is in the checkout. The times of a later day stand still, and one
 *   that has become today at midnight is an order of today.
 * - Now counts without its seconds, as in the storefront.
 * - Clock changes: lead times are real minutes, opening hours are what the
 *   clock on the wall shows. A closing time that comes twice is the second one,
 *   an opening time the first; one that is skipped is as much later.
 */
final readonly class OrderingWindow
{
    public const string PAUSED = 'shopbite-ordering-paused';
    public const string HOLIDAY = 'shopbite-ordering-holiday';
    public const string CLOSED = 'shopbite-ordering-closed';

    public const string WISH_UNREADABLE = 'shopbite-ordering-wish-unreadable';
    public const string WISH_PAST = 'shopbite-ordering-wish-past';
    public const string WISH_TOO_SOON = 'shopbite-ordering-wish-too-soon';
    public const string WISH_TOO_FAR = 'shopbite-ordering-wish-too-far';
    public const string WISH_HOLIDAY = 'shopbite-ordering-wish-holiday';
    public const string WISH_CLOSED = 'shopbite-ordering-wish-closed';

    public const int GRACE_MINUTES = 5;

    private const string TIME_PATTERN = '/^(\d{2}):(\d{2})$/';

    public function __construct(
        private BusinessHourCollection $businessHours,
        private HolidayCollection $holidays,
        private \DateTimeZone $timeZone,
        private int $deliveryMinutes,
    ) {
    }

    /**
     * Null when ordering is possible, else HOLIDAY or CLOSED.
     */
    public function closedReason(\DateTimeImmutable $now): ?string
    {
        $now = $now->setTimezone($this->timeZone);
        $today = $now->setTime(0, 0);

        if ($this->isHoliday($today)) {
            return self::HOLIDAY;
        }

        $earliest = $now->setTimestamp($now->getTimestamp() + 60 * ($this->deliveryMinutes - self::GRACE_MINUTES));

        // Yesterday's intervals count only as far as they run past midnight.
        foreach ([$today->modify('-1 day'), $today] as $day) {
            if ($day < $today && $this->isHoliday($day)) {
                continue;
            }
            foreach ($this->intervals($day) as [, $end]) {
                if ($end >= $earliest) {
                    return null;
                }
            }
        }

        return self::CLOSED;
    }

    /**
     * Rows 2 to 12 of the table above.
     */
    public function decide(\DateTimeImmutable $now, \DateTimeImmutable $wishedAt, int $preorderDays): WishDecision
    {
        $wishedAt = $wishedAt->setTimezone($this->timeZone);
        $minute = $now->setTimezone($this->timeZone)->setTimestamp(60 * intdiv($now->getTimestamp(), 60));
        $today = $minute->setTime(0, 0);
        $earliest = $minute->setTimestamp($minute->getTimestamp() + 60 * ($this->deliveryMinutes - self::GRACE_MINUTES));

        if ($wishedAt < min($minute, $earliest)) {
            return WishDecision::refused(self::WISH_PAST);
        }

        $day = $wishedAt->setTime(0, 0);
        $refusal = null;
        foreach ([$day->modify('-1 day'), $day] as $serviceDay) {
            $daysAhead = self::daysBetween($today, $serviceDay);
            foreach ($this->services($serviceDay) as [$opens, $closes]) {
                if ($wishedAt < $opens || $wishedAt > $closes) {
                    continue;
                }
                $reason = $daysAhead <= 0
                    ? $this->refusalForToday($today, $serviceDay, $wishedAt < $earliest)
                    : $this->refusalForLater($serviceDay, $daysAhead > $preorderDays, $wishedAt->getTimestamp() < $opens->getTimestamp() + 60 * $this->deliveryMinutes);
                if ($reason === null) {
                    return $daysAhead <= 0 ? WishDecision::today() : WishDecision::later(Preorder::of($wishedAt, $serviceDay, $this->deliveryMinutes, $now));
                }
                $refusal ??= $reason;
            }
        }

        return WishDecision::refused($refusal ?? match (true) {
            self::daysBetween($today, $day) > $preorderDays => self::WISH_TOO_FAR,
            $this->isHoliday($day) => self::WISH_HOLIDAY,
            default => self::WISH_CLOSED,
        });
    }

    /**
     * Rows 3 to 5.
     */
    private function refusalForToday(\DateTimeImmutable $today, \DateTimeImmutable $serviceDay, bool $isTooSoon): ?string
    {
        return match (true) {
            $this->isHoliday($serviceDay), $this->isHoliday($today) => self::WISH_HOLIDAY,
            $isTooSoon => self::WISH_TOO_SOON,
            default => null,
        };
    }

    /**
     * Rows 6 to 9.
     */
    private function refusalForLater(\DateTimeImmutable $serviceDay, bool $isTooFar, bool $isBeforeFirstMoment): ?string
    {
        return match (true) {
            $isTooFar => self::WISH_TOO_FAR,
            $this->isHoliday($serviceDay) => self::WISH_HOLIDAY,
            $isBeforeFirstMoment => self::WISH_CLOSED,
            default => null,
        };
    }

    /**
     * Calendar days from one day to another, whatever the clock does in between.
     */
    private static function daysBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $utc = new \DateTimeZone('UTC');

        return intdiv(
            new \DateTimeImmutable($to->format('Y-m-d'), $utc)->getTimestamp() - new \DateTimeImmutable($from->format('Y-m-d'), $utc)->getTimestamp(),
            86400,
        );
    }

    /**
     * The openings of a day as a guest sees them, for wished moments: one up to 24:00 lasts as long
     * as the one that goes on from 00:00 on the next day.
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}>
     */
    private function services(\DateTimeImmutable $day): array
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

    private function isHoliday(\DateTimeImmutable $day): bool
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
