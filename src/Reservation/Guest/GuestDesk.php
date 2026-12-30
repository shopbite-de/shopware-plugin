<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Psr\Clock\ClockInterface;
use ShopBite\Reservation\BookWork;
use ShopBite\Reservation\DiningTable;
use ShopBite\Reservation\Entry;
use ShopBite\Reservation\Reservation;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationSettings;
use ShopBite\Reservation\ReservationStates;
use ShopBite\Reservation\ReservationSteps;
use ShopBite\Reservation\ReservationStore;
use ShopBite\Reservation\RestaurantCalendar;
use ShopBite\Reservation\Step;
use ShopBite\Reservation\StepDecision;
use ShopBite\Reservation\VisitTime;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\NativeClock;

/**
 * What guests do with the reservation book, without a login: ask what is free, send a request, look
 * at it and cancel it. Every request waits for the staff (ReservationBook::step()).
 *
 * Answers are arrays in the shape of the README. They name the guest's own reservation, but no name
 * and no number, and of other guests only that a time is taken.
 *
 * A request, first match, top down:
 *
 * | # | the request                                                        | answer                      |
 * | - | ------------------------------------------------------------------ | --------------------------- |
 * | 1 | the feature is `off`                                               | 409 off                     |
 * | 2 | the same attempt is stored                                         | that reservation as it is now, whatever else is sent |
 * | 3 | guests cannot ask online: `book`                                   | 409 off                     |
 * | 4 | a larger group than online, or MAX_OPEN requests are unanswered    | 409, please call            |
 * | 5 | the time is not offered, or no table is free                       | 409 with the times that are |
 * | 6 | the client has sent too many (GuestLimits)                         | 429                         |
 * | 7 | under the lock 1 to 5 again                                        | as above                    |
 * | 8 | the best table of the room that was offered                        | 201, and the answer names it |
 *
 * - A restaurant goes back to `book` when it is overrun. Whoever has asked already still has to see
 *   the request and cancel it, so status() and cancel() need only that the feature is not `off`.
 * - Rows 1 to 5 come first without the lock: a request that cannot succeed neither makes the staff
 *   wait nor uses up what the client may send.
 * - Row 7 is where two guests meet. Whoever comes second gets another table of the same room at the
 *   same time, or the times that are left.
 * - No answer depends on the telephone number: anybody can send any number, so it must neither say
 *   whether that number has asked for a table nor keep its owner out. The staff sees how many
 *   requests have the same one (Reservation::$sameNumber).
 * - The times in a refusal are found after the lock is released.
 */
final readonly class GuestDesk
{
    /** Unanswered requests of one restaurant. */
    public const int MAX_OPEN = 20;


    private const int MAX_OPTIONS = 4;
    private const int MINUTES_BETWEEN = 30;
    /** So near to the wished time an option is better than any other day. */
    private const int MINUTES_AROUND = 120;
    /** How many open days are looked at when the wished day has nothing. */
    private const int NEXT_DAYS = 3;

    private const string GROUP = 'groupTooLarge';
    private const string TOO_MANY = 'tooManyRequests';
    private const string NOTHING = 'nothingFree';

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(
        private ReservationStore $store,
        private RestaurantCalendar $calendar,
        private BookWork $work,
        private GuestCode $code,
        private GuestLimits $limits,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * What the form needs, or null when guests cannot ask online. The shop reads it with every
     * other setting, so it must not fail while an update has not created the tables yet.
     *
     * @return array{largestGroup: int, daysAhead: int}|null
     */
    public function form(string $salesChannelId): ?array
    {
        try {
            $settings = $this->store->settings($salesChannelId);
        } catch (TableNotFoundException) {
            return null;
        }
        $largestGroup = $settings->isOnline() ? $this->largestGroup($settings, $this->tables($salesChannelId)) : 0;

        return $largestGroup === 0 ? null : ['largestGroup' => $largestGroup, 'daysAhead' => $settings->daysAhead()];
    }

    /**
     * The wished time when a table is free, else the nearest ones, else those of the next open days.
     *
     * @param string $day  Y-m-d
     * @param string $time H:i
     *
     * @return array<string, mixed>
     */
    public function options(string $salesChannelId, int $people, string $day, string $time, Context $context): array
    {
        $settings = $this->settingsWhenOnline($salesChannelId);
        $timeZone = $this->timeZone($salesChannelId);
        $times = $this->times($salesChannelId, $timeZone, $settings, $context);
        $wishedDay = new \DateTimeImmutable($day, $timeZone);

        return $this->offer($salesChannelId, $timeZone, $settings, $times, $people, $wishedDay, $times->moment($wishedDay, $time));
    }

    /**
     * @return array{array<string, mixed>, bool} the reservation with its code, and whether this request made it
     */
    public function request(string $salesChannelId, Entry $entry, ?string $address, Context $context): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $timeZone = $this->timeZone($salesChannelId);
        $stored = $this->ofAttempt($salesChannelId, $timeZone, $entry, $settings);
        if ($stored !== null) {
            return [$stored, false];
        }
        self::assertOnline($settings);

        $reason = null;
        if ($this->store->countRequests($salesChannelId, $this->clock->now()) < self::MAX_OPEN
            && $this->place($salesChannelId, $settings, $this->times($salesChannelId, $timeZone, $settings, $context), $entry) !== null) {
            $this->limits->send($address);
            // Read before the lock like for an entry of the staff, and slow enough to stay out of it.
            $hours = $this->calendar->openingHours($salesChannelId, $timeZone, $this->clock->now(), $context);
            $answer = $this->work->run($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $timeZone, $entry, $hours): array|string|null {
                self::assertOn($settings);
                $stored = $this->ofAttempt($salesChannelId, $timeZone, $entry, $settings);
                if ($stored !== null) {
                    return [$stored, false];
                }
                self::assertOnline($settings);
                $now = $this->clock->now();
                if ($this->store->countRequests($salesChannelId, $now) >= self::MAX_OPEN) {
                    return self::TOO_MANY;
                }
                $times = new GuestTimes($hours, $timeZone, $settings, $now);
                $table = $this->place($salesChannelId, $settings, $times, $entry);
                if ($table === null) {
                    return null;
                }
                $id = Uuid::randomHex();
                $endsAt = VisitTime::after($entry->startsAt, $settings->minutesFor($entry->people));
                $this->store->insert($salesChannelId, $id, $entry, $times->dayOf($entry->startsAt)->format('Y-m-d'), $endsAt, $now, $times->holdUntil($entry->startsAt));
                $this->store->assign($id, [$table->id]);

                return [$this->withCode($this->existing($salesChannelId, $id, $settings, $now), $timeZone, $now), true];
            }, $context);
            if (\is_array($answer)) {
                return $answer;
            }
            $reason = $answer;
        }

        $times = $this->times($salesChannelId, $timeZone, $settings, $context);

        throw new ReservationRefused(ReservationRefused::NOT_AVAILABLE, $reason === null
            ? $this->offer($salesChannelId, $timeZone, $settings, $times, $entry->people, $times->dayOf($entry->startsAt), $entry->startsAt)
            : self::nothing($timeZone, $entry->people, $reason));
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $salesChannelId, #[\SensitiveParameter] string $code): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $timeZone = $this->timeZone($salesChannelId);
        $now = $this->clock->now();

        return self::shown($this->existing($salesChannelId, $this->idOf($code), $settings, $now), $timeZone, $now);
    }

    /**
     * @return array<string, mixed> the reservation as it is afterwards
     */
    public function cancel(string $salesChannelId, #[\SensitiveParameter] string $code, Context $context): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $id = $this->idOf($code);
        $timeZone = $this->timeZone($salesChannelId);
        $now = $this->clock->now();
        // Without the lock first: the staff waits for it, and most repetitions change nothing.
        $reservation = $this->existing($salesChannelId, $id, $settings, $now);
        if (!self::canCancel($reservation, $timeZone, $now)) {
            return self::shown($reservation, $timeZone, $now);
        }

        return $this->work->run($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $timeZone, $id, $context): array {
            self::assertOn($settings);
            $now = $this->clock->now();
            $reservation = $this->existing($salesChannelId, $id, $settings, $now);
            if (!self::canCancel($reservation, $timeZone, $now)) {
                return self::shown($reservation, $timeZone, $now);
            }
            $this->store->update($id, Step::Cancel, ['cancelled_at' => $now, 'cancelled_by' => Reservation::BY_GUEST, 'hold_until' => null], $now);
            $this->work->transition($id, ReservationStates::ACTION_CANCEL, $context);

            return self::shown($this->existing($salesChannelId, $id, $settings, $now), $timeZone, $now);
        }, $context);
    }

    /**
     * False when that has happened already.
     *
     * @throws ReservationRefused when it is too late
     */
    private static function canCancel(Reservation $reservation, \DateTimeZone $timeZone, \DateTimeImmutable $now): bool
    {
        return match (ReservationSteps::guestCancels($reservation, $now)) {
            StepDecision::Apply => true,
            StepDecision::Same => false,
            default => throw new ReservationRefused(ReservationRefused::STEP_NOT_POSSIBLE, ['reservation' => self::shown($reservation, $timeZone, $now)]),
        };
    }

    /**
     * The table for a request, null when it cannot be had.
     */
    private function place(string $salesChannelId, ReservationSettings $settings, GuestTimes $times, Entry $entry): ?DiningTable
    {
        $tables = $this->tables($salesChannelId);
        if ($entry->people > $this->largestGroup($settings, $tables) || $times->at($entry->startsAt) !== GuestTime::Offered) {
            return null;
        }
        $endsAt = VisitTime::after($entry->startsAt, $settings->minutesFor($entry->people));
        $now = $this->clock->now();

        return $tables->best($this->store->tableUses($salesChannelId, $entry->startsAt, $endsAt, null, $now), $entry->people, $entry->startsAt, $endsAt, $now, $entry->roomId);
    }

    /**
     * @return array<string, mixed>
     */
    private function offer(string $salesChannelId, \DateTimeZone $timeZone, ReservationSettings $settings, GuestTimes $times, int $people, \DateTimeImmutable $day, \DateTimeImmutable $wish): array
    {
        $tables = $this->tables($salesChannelId);
        if ($people > $this->largestGroup($settings, $tables)) {
            return self::nothing($timeZone, $people, self::GROUP);
        }
        if ($this->store->countRequests($salesChannelId, $this->clock->now()) >= self::MAX_OPEN) {
            return self::nothing($timeZone, $people, self::TOO_MANY);
        }

        $free = $this->free($salesChannelId, $settings, $tables, $people, $times->ofDay($times->dayOf($wish)));
        $wished = $times->at($wish);
        $options = isset($free[$wish->getTimestamp()]) ? [$free[$wish->getTimestamp()]] : [];
        if ($options === []) {
            $wished = $wished === GuestTime::Offered ? GuestTime::Taken : $wished;
            $options = self::nearest($free, $wish, true) ?: self::nearest($free, $wish, false);
        }
        if ($options === []) {
            $seen = 0;
            foreach ($times->daysAfter($day) as $next => $starts) {
                $sameTime = $times->moment($next, $wish->setTimezone($timeZone)->format('H:i'));
                $options = [...$options, ...\array_slice(self::nearest($this->free($salesChannelId, $settings, $tables, $people, $starts), $sameTime, true), 0, 1)];
                if (++$seen === self::NEXT_DAYS) {
                    break;
                }
            }
        }

        return [
            'timeZone' => $timeZone->getName(),
            'people' => $people,
            'wished' => $wished->value,
            'options' => array_map(static fn (array $option): array => [
                'day' => $times->dayOf($option[0])->format('Y-m-d'),
                'startsAt' => $option[0]->setTimezone($timeZone)->format(\DATE_ATOM),
                'endsAt' => $option[1]->setTimezone($timeZone)->format(\DATE_ATOM),
                'room' => ['id' => $option[2]->roomId, 'name' => $option[2]->roomName],
                'table' => ['name' => $option[2]->name],
            ], $options),
            'reason' => $options === [] ? self::NOTHING : null,
        ];
    }

    /**
     * Nothing to offer online: please call.
     *
     * @return array<string, mixed>
     */
    private static function nothing(\DateTimeZone $timeZone, int $people, string $reason): array
    {
        return ['timeZone' => $timeZone->getName(), 'people' => $people, 'wished' => null, 'options' => [], 'reason' => $reason];
    }

    /**
     * Those of the starts at which a table is free. One query for all of them.
     *
     * @param list<\DateTimeImmutable> $starts of one day, in order
     *
     * @return array<int, array{\DateTimeImmutable, \DateTimeImmutable, DiningTable}> timestamp => start, end, table
     */
    private function free(string $salesChannelId, ReservationSettings $settings, GuestTables $tables, int $people, array $starts): array
    {
        if ($starts === []) {
            return [];
        }
        $minutes = $settings->minutesFor($people);
        $now = $this->clock->now();
        $uses = $this->store->tableUses($salesChannelId, $starts[0], VisitTime::after($starts[\count($starts) - 1], $minutes), null, $now);
        $free = [];
        foreach ($starts as $start) {
            $end = VisitTime::after($start, $minutes);
            $table = $tables->best($uses, $people, $start, $end, $now);
            if ($table !== null) {
                $free[$start->getTimestamp()] = [$start, $end, $table];
            }
        }

        return $free;
    }

    /**
     * The nearest first, the earlier one of two that are as near, and some time between them.
     *
     * @param array<int, array{\DateTimeImmutable, \DateTimeImmutable, DiningTable}> $free by timestamp, in order
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable, DiningTable}>
     */
    private static function nearest(array $free, \DateTimeImmutable $wish, bool $onlyAround): array
    {
        $wished = $wish->getTimestamp();
        uksort($free, static fn (int $one, int $other): int => [abs($one - $wished), $one] <=> [abs($other - $wished), $other]);
        $options = [];
        foreach ($free as $start => $option) {
            if (\count($options) === self::MAX_OPTIONS || ($onlyAround && abs($start - $wished) > 60 * self::MINUTES_AROUND)) {
                break;
            }
            if (array_all(array_keys($options), static fn (int $other): bool => abs($start - $other) >= 60 * self::MINUTES_BETWEEN)) {
                $options[$start] = $option;
            }
        }

        return array_values($options);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function ofAttempt(string $salesChannelId, \DateTimeZone $timeZone, Entry $entry, ReservationSettings $settings): ?array
    {
        $id = $this->store->idOfAttempt($salesChannelId, $entry->attemptId);
        $now = $this->clock->now();

        return $id === null ? null : $this->withCode($this->existing($salesChannelId, $id, $settings, $now), $timeZone, $now);
    }

    /**
     * @return array<string, mixed>
     */
    private function withCode(Reservation $reservation, \DateTimeZone $timeZone, \DateTimeImmutable $now): array
    {
        return ['code' => $this->code->of($reservation->id), ...self::shown($reservation, $timeZone, $now)];
    }

    /**
     * What the guest sees of the reservation. Without name, number and note, because links are
     * passed on; and what the staff notes about the evening (seated, did not come) stays with them.
     *
     * | stored                                 | shown                                    |
     * | -------------------------------------- | ---------------------------------------- |
     * | confirmed, seated                      | confirmed until the planned end, then over |
     * | seated and freed, no_show              | over                                     |
     * | requested, expired, declined, cancelled | the same                                |
     *
     * @return array<string, mixed>
     */
    private static function shown(Reservation $reservation, \DateTimeZone $timeZone, \DateTimeImmutable $now): array
    {
        $local = static fn (?\DateTimeImmutable $moment): ?string => $moment?->setTimezone($timeZone)->format(\DATE_ATOM);
        $isTheirs = \in_array($reservation->state, ReservationStates::BLOCKING, true);
        $isOver = $reservation->state === ReservationStates::NO_SHOW
            || (\in_array($reservation->state, [ReservationStates::CONFIRMED, ReservationStates::SEATED], true) && ($reservation->freedAt !== null || $reservation->endsAt <= $now));

        return [
            'state' => match (true) {
                $isOver => 'over',
                $reservation->state === ReservationStates::SEATED => ReservationStates::CONFIRMED,
                default => $reservation->state,
            },
            'timeZone' => $timeZone->getName(),
            'day' => $reservation->day,
            'startsAt' => $local($reservation->startsAt),
            'endsAt' => $local($reservation->endsAt),
            'people' => $reservation->people,
            // Of no use, and somebody else's, once they do not have it any more.
            'tables' => $isTheirs && !$isOver
                ? array_map(static fn (DiningTable $table): array => ['name' => $table->name, 'roomName' => $table->roomName], $reservation->tables)
                : [],
            'holdUntil' => $reservation->state === ReservationStates::REQUESTED ? $local($reservation->holdUntil) : null,
            'canCancel' => ReservationSteps::guestCancels($reservation, $now) === StepDecision::Apply,
        ];
    }

    private function idOf(#[\SensitiveParameter] string $code): string
    {
        return $this->code->reservationId($code) ?? throw new ReservationRefused(ReservationRefused::NOT_FOUND);
    }

    private function existing(string $salesChannelId, string $id, ReservationSettings $settings, \DateTimeImmutable $now): Reservation
    {
        return $this->store->find($salesChannelId, $id, $settings->keptSince($now), $now) ?? throw new ReservationRefused(ReservationRefused::NOT_FOUND);
    }

    private function times(string $salesChannelId, \DateTimeZone $timeZone, ReservationSettings $settings, Context $context): GuestTimes
    {
        $now = $this->clock->now();

        return new GuestTimes($this->calendar->openingHours($salesChannelId, $timeZone, $now, $context), $timeZone, $settings, $now);
    }

    private function tables(string $salesChannelId): GuestTables
    {
        return new GuestTables($this->store->tables($salesChannelId));
    }

    private function largestGroup(ReservationSettings $settings, GuestTables $tables): int
    {
        return min($settings->largestOnlineGroup(), $tables->largestGroup());
    }

    private function timeZone(string $salesChannelId): \DateTimeZone
    {
        return $this->calendar->timeZone($salesChannelId) ?? throw new ReservationRefused(ReservationRefused::CHANNEL_NOT_FOUND);
    }

    private function settingsWhenOnline(string $salesChannelId): ReservationSettings
    {
        $settings = $this->store->settings($salesChannelId);
        self::assertOnline($settings);

        return $settings;
    }

    private function settingsWhenOn(string $salesChannelId): ReservationSettings
    {
        $settings = $this->store->settings($salesChannelId);
        self::assertOn($settings);

        return $settings;
    }

    private static function assertOn(ReservationSettings $settings): void
    {
        if (!$settings->isOn()) {
            throw new ReservationRefused(ReservationRefused::OFF);
        }
    }

    private static function assertOnline(ReservationSettings $settings): void
    {
        if (!$settings->isOnline()) {
            throw new ReservationRefused(ReservationRefused::OFF);
        }
    }
}
