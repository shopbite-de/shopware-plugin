<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Ordering;

use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Holiday\HolidayCollection;

/**
 * Whether an order can be placed now, by the rule of the storefront's delivery
 * time selection: not on a holiday (whole days in the shop's time zone), and
 * only while a service of today, or of last night, ends no earlier than now
 * plus the delivery time. An order before opening is for later today and allowed.
 * A few minutes of grace cover the time a customer spends in the checkout.
 *
 * With a wished moment (`shopbiteWishedAt`) decide() is asked instead, and now
 * only says what is past, what is today and what is too soon. The day of a
 * moment is the day its service opened: 00:30 in Friday's 18:00–02:00 is
 * Friday's, see the second table. First match, top down:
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
 * The hours after midnight, with or without a wished moment (services:
 * OpeningHours::ownServices()). Night: 18:00–02:00 on Friday, or the same in two
 * rows, 18:00–24:00 on Friday and 00:00–02:00 on Saturday. Own row: 00:00–02:00
 * on Saturday when Friday is closed, or closes before 24:00. All day: 00:00–24:00
 * on both days.
 *
 * | # | hours   | holiday  | 00:30 on Saturday is | an order for it                      |
 * | - | ------- | -------- | -------------------- | ------------------------------------ |
 * | A | night   | none     | Friday's             | taken                                |
 * | B | night   | Friday   | Friday's             | refused, before and after midnight   |
 * | C | night   | Saturday | Friday's             | taken up to midnight, refused after  |
 * | D | own row | none     | Saturday's           | taken                                |
 * | E | own row | Friday   | Saturday's           | taken                                |
 * | F | own row | Saturday | Saturday's           | refused, before and after midnight   |
 * | G | all day | none     | Saturday's           | taken                                |
 * | H | all day | Friday   | Saturday's           | taken                                |
 * | I | all day | Saturday | Saturday's           | refused, before and after midnight   |
 *
 * - Any row up to 24:00 that began after 00:00 makes the next day's row from
 *   00:00 its own, a daytime row too: open around the clock in two rows (00:00–12:00
 *   and 12:00–24:00) is a night, so a holiday also closes the next morning (B).
 * - A moment in two services is accepted when one of them takes it, else the
 *   earlier one gives the reason.
 * - A holiday closes the services that begin on it, to their end after midnight
 *   (B). One that began the day before still runs into it, but only for orders
 *   placed before midnight (C): on a holiday nothing is taken for today (3), as
 *   without a wished moment.
 * - Row 2 leaves the grace to a lead time below GRACE_MINUTES: such an order
 *   may be wished for up to a few minutes ago.
 * - Today starts at opening time, a later day at opening plus lead time: the
 *   kitchen starts when it opens, nobody has seen the order before.
 * - The grace is only for today, where the first possible time moves on while
 *   the guest is in the checkout. The times of a later day stand still, and one
 *   that has become today at midnight is an order of today.
 * - Now counts without its seconds, as in the storefront. Without a wished
 *   moment it counts with them: the last minute is over a few seconds earlier.
 * - Clock changes: lead times are real minutes, opening hours are what the
 *   clock on the wall shows. A closing time that comes twice is the second one,
 *   an opening time the first; one that is skipped is as much later. Only on the
 *   day itself: 02:30 on the morning after it is 02:30.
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

    private OpeningHours $hours;

    public function __construct(
        BusinessHourCollection $businessHours,
        HolidayCollection $holidays,
        private \DateTimeZone $timeZone,
        private int $deliveryMinutes,
    ) {
        $this->hours = new OpeningHours($businessHours, $holidays, $timeZone);
    }

    /**
     * Null when ordering is possible, else HOLIDAY or CLOSED.
     */
    public function closedReason(\DateTimeImmutable $now): ?string
    {
        $now = $now->setTimezone($this->timeZone);
        $today = $now->setTime(0, 0);

        if ($this->hours->isHoliday($today)) {
            return self::HOLIDAY;
        }

        $earliest = $now->setTimestamp($now->getTimestamp() + 60 * ($this->deliveryMinutes - self::GRACE_MINUTES));

        // Yesterday's services count only as far as they run past midnight.
        foreach ([$today->modify('-1 day'), $today] as $day) {
            if ($day < $today && $this->hours->isHoliday($day)) {
                continue;
            }
            foreach ($this->hours->ownServices($day) as [, $end]) {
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
            foreach ($this->hours->ownServices($serviceDay) as [$opens, $closes]) {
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
            $this->hours->isHoliday($day) => self::WISH_HOLIDAY,
            default => self::WISH_CLOSED,
        });
    }

    /**
     * Rows 3 to 5.
     */
    private function refusalForToday(\DateTimeImmutable $today, \DateTimeImmutable $serviceDay, bool $isTooSoon): ?string
    {
        return match (true) {
            $this->hours->isHoliday($serviceDay), $this->hours->isHoliday($today) => self::WISH_HOLIDAY,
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
            $this->hours->isHoliday($serviceDay) => self::WISH_HOLIDAY,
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
}
