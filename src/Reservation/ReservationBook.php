<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use Psr\Clock\ClockInterface;
use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Reservation\Deletion\DeleteOldReservationsTask;
use ShopBite\Reservation\Expiry\ExpireRequestsTask;
use ShopBite\Reservation\Guest\GuestTimes;
use ShopBite\Reservation\Push\GuestMessages;
use ShopBite\Reservation\Push\PushRoundsTask;
use ShopBite\Reservation\Push\PushStore;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\NativeClock;

/**
 * The reservation book of a restaurant. Everything that takes a table (a new entry, a move, a
 * change, a seat after a no-show or at other tables, guests without a reservation, a restore, a
 * resume, the late answer to a request; a guest's request in GuestDesk) and everything that changes tables runs in
 * ReservationStore::locked(), so "is it free" and the write are one step.
 *
 * When a reservation takes its tables: TableUse. Only the part of a visit that is still to come
 * counts: a table freed ten minutes ago can go to guests who came five minutes ago.
 *
 * Answers are arrays in the shape of the README.
 */
final readonly class ReservationBook
{
    private const int MAX_UNANSWERED = 100;

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(
        private ReservationStore $store,
        private RestaurantCalendar $calendar,
        private BookWork $work,
        private GuestMessages $messages,
        private PushStore $devices,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * The sales channel exists; its time zone, which every other method takes.
     */
    public function timeZone(string $salesChannelId): \DateTimeZone
    {
        return $this->calendar->timeZone($salesChannelId) ?? throw new ReservationRefused(ReservationRefused::CHANNEL_NOT_FOUND);
    }

    /**
     * @return array<string, mixed>
     */
    public function settings(string $salesChannelId, \DateTimeZone $timeZone): array
    {
        return $this->store->settings($salesChannelId)->toArray($timeZone, $this->clock->now());
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function changeSettings(string $salesChannelId, \DateTimeZone $timeZone, array $body): array
    {
        // Refuses a wrong body before anything is written.
        new ReservationSettings()->with($body);
        $now = $this->clock->now();
        $sendsPush = $this->store->locked($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $body, $now): bool {
            $changed = $settings->with($body);
            $this->store->writeSettings($salesChannelId, $changed, $now);
            if ($settings->sendsPush() && !$changed->sendsPush()) {
                $this->devices->removeAll($salesChannelId);
            }

            return $changed->sendsPush();
        }, $now);
        // An update of the plugin that runs with the old container does not register new tasks. Then
        // nothing would ever delete the guest data that is entered from now on. Not with
        // Shopware's TaskRegistry: it puts off every queued task of the shop.
        if (\array_key_exists('reservations', $body)) {
            $this->store->schedule(DeleteOldReservationsTask::class, $now);
            if ($body['reservations'] === ReservationSettings::ONLINE) {
                $this->store->schedule(ExpireRequestsTask::class, $now);
            }
        }
        if ($sendsPush) {
            $this->store->schedule(PushRoundsTask::class, $now);
            $this->devices->resumeTask($now);
        } elseif (\array_key_exists('push', $body) || \array_key_exists('reservations', $body)) {
            $this->devices->restTask($now);
        }

        return $this->settings($salesChannelId, $timeZone);
    }

    /**
     * @return array<string, mixed>
     */
    public function tables(string $salesChannelId): array
    {
        return $this->plan($salesChannelId, $this->settingsWhenOn($salesChannelId));
    }

    /**
     * @return array<string, mixed>
     */
    public function replaceTables(string $salesChannelId, RoomPlan $plan): array
    {
        $this->store->locked($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $plan): void {
            self::assertOn($settings);
            if ($this->store->rooms($salesChannelId) === $plan->rooms) {
                return;
            }
            if ($plan->revision !== $settings->tablesRevision) {
                throw new ReservationRefused(ReservationRefused::TABLES_CHANGED, ['present' => $this->plan($salesChannelId, $settings)]);
            }
            if ($this->store->belongToOthers($salesChannelId, [...$plan->roomIds(), ...$plan->tableIds()])) {
                throw ReservationRefused::invalid('rooms', 'must not use ids of another sales channel.');
            }
            $now = $this->clock->now();
            $upcoming = array_diff_key($this->store->upcoming($salesChannelId, $now), array_flip($plan->tableIds()));
            if ($upcoming !== []) {
                $inUse = array_values(array_filter($this->store->tables($salesChannelId), static fn (DiningTable $table): bool => isset($upcoming[$table->id])));

                throw new ReservationRefused(ReservationRefused::TABLE_IN_USE, ['tables' => array_map(
                    static fn (DiningTable $table): array => ['id' => $table->id, 'name' => $table->name, 'upcoming' => $upcoming[$table->id]],
                    $inUse,
                )]);
            }
            $this->store->replaceRooms($salesChannelId, $plan, $now);
        });

        return $this->tables($salesChannelId);
    }

    /**
     * @param string       $from  Y-m-d
     * @param positive-int $count how many days
     *
     * @return array<string, mixed>
     */
    public function days(string $salesChannelId, \DateTimeZone $timeZone, string $from, int $count, Context $context): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $now = $this->clock->now();
        $first = new \DateTimeImmutable($from, $timeZone);
        $hours = $this->calendar->openingHours($salesChannelId, $timeZone, $first, $context);
        $days = [];
        for ($index = 0; $index < $count; ++$index) {
            $days[] = self::openings($hours, $first->modify('+' . $index . ' days'));
        }

        return [
            'timeZone' => $timeZone->getName(),
            'days' => $days,
            'reservations' => array_map(
                static fn (Reservation $reservation): array => $reservation->toArray($timeZone, $now),
                $this->store->ofDays($salesChannelId, $from, $first->modify('+' . ($count - 1) . ' days')->format('Y-m-d'), $settings->keptSince($now), $now),
            ),
        ];
    }

    /**
     * What guests have asked for online and still wait for, whatever the day: the requests, and those
     * that expired without an answer while their visit has not begun.
     *
     * @return array<string, mixed>
     */
    public function requests(string $salesChannelId, \DateTimeZone $timeZone): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $now = $this->clock->now();
        // One more than the answer has, to know whether there are more.
        $reservations = $this->store->unanswered($salesChannelId, self::MAX_UNANSWERED + 1, $settings->keptSince($now), $now);

        return [
            'timeZone' => $timeZone->getName(),
            'truncated' => \count($reservations) > self::MAX_UNANSWERED,
            'reservations' => array_map(
                static fn (Reservation $reservation): array => $reservation->toArray($timeZone, $now),
                \array_slice($reservations, 0, self::MAX_UNANSWERED),
            ),
        ];
    }

    /**
     * What a new entry, or a step of the given reservation, could take. Reserves nothing.
     *
     * @param int|null                $people   null = those of the reservation
     * @param \DateTimeImmutable|null $startsAt null = the time of the reservation
     * @param Step|null               $step     Seat = the guests of the reservation sit down now, Change = the visit gets the length for $people
     *
     * @return array<string, mixed>
     */
    public function freeTables(string $salesChannelId, \DateTimeZone $timeZone, ?int $people, ?\DateTimeImmutable $startsAt, ?string $reservationId, ?Step $step, Context $context): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $now = $this->clock->now();
        $reservation = $reservationId === null ? null : $this->existing($salesChannelId, $reservationId, $settings, $now);
        $people ??= $reservation->people ?? throw ReservationRefused::invalid('people', 'is needed without reservationId.');
        $start = $startsAt ?? $reservation->startsAt ?? throw ReservationRefused::invalid('startsAt', 'is needed without reservationId.');
        $end = $reservation !== null
            ? self::endOf($reservation, $start, $step === Step::Change ? $people : $reservation->people, $settings)
            : VisitTime::after($start, $settings->minutesFor($people));
        if ($reservation !== null && $start->getTimestamp() === $reservation->startsAt->getTimestamp()) {
            // As for the steps: what is still open can be moved or seated after its planned end.
            if ($end <= $now && !\in_array($reservation->state, ReservationStates::BLOCKING, true)) {
                throw new ReservationRefused(ReservationRefused::OVER);
            }
            $day = $reservation->day;
        } else {
            $day = VisitTime::dayOf($this->calendar->openingHours($salesChannelId, $timeZone, $start, $context), $timeZone, $start, $end, $now);
        }

        return [
            'day' => $day,
            'startsAt' => $start->setTimezone($timeZone)->format(\DATE_ATOM),
            'endsAt' => $end->setTimezone($timeZone)->format(\DATE_ATOM),
            ...$this->free($salesChannelId, $people, self::from($start, $now, $step === Step::Seat, $reservation), $end, $now, $reservation)->toArray(),
        ];
    }

    /**
     * Every time of a day a visit can start at, with the tables it would get: the same rules as
     * for an entry (enter()) or, with a reservation, for the step `change` (apply()). Left out are the
     * times that are refused for another reason than the tables. Reserves nothing.
     *
     * | the start                                                          | in the list            |
     * | ------------------------------------------------------------------ | ---------------------- |
     * | an opening of this day, and each quarter hour until before closing | yes                    |
     * | that belongs to a service of the day before (VisitTime)            | in the list of that day |
     * | on a holiday, over by now, too far ahead (VisitTime)               | no                     |
     * | the present one of the reservation                                 | always                 |
     * | another one, for seated guests                                     | no                     |
     * | any, for a reservation that cannot be changed                      | no                     |
     *
     * The number of queries does not depend on the times, tables or reservations.
     *
     * @param string   $day    Y-m-d
     * @param int|null $people null = those of the reservation
     *
     * @return array<string, mixed>
     */
    public function freeTimes(string $salesChannelId, \DateTimeZone $timeZone, string $day, ?int $people, ?string $reservationId, Context $context): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $now = $this->clock->now()->setTimezone($timeZone);
        $reservation = $reservationId === null ? null : $this->existing($salesChannelId, $reservationId, $settings, $now);
        $people ??= $reservation->people ?? throw ReservationRefused::invalid('people', 'is needed without reservationId.');
        $midnight = new \DateTimeImmutable($day, $timeZone);
        $hours = $this->calendar->openingHours($salesChannelId, $timeZone, $midnight, $context);

        $visits = [];
        foreach (self::starts($hours, $midnight, $reservation) as $start) {
            $change = $reservation === null ? null : new StepRequest(Step::Change, $reservation->revision, $start, null, ['people' => $people]);
            if ($reservation !== null && $change !== null && !\in_array(ReservationSteps::decide($reservation, $change, $now), [StepDecision::Apply, StepDecision::Same], true)) {
                continue;
            }
            $end = $reservation === null ? VisitTime::after($start, $settings->minutesFor($people)) : self::endOf($reservation, $start, $people, $settings);

            try {
                $visitDay = $reservation !== null && $change !== null && !ReservationSteps::isNewTime($reservation, $change)
                    ? $reservation->day
                    : VisitTime::dayOf($hours, $timeZone, $start, $end, $now);
            } catch (ReservationRefused) {
                continue;
            }
            if ($visitDay === $day) {
                $from = self::from($start, $now, false, $reservation);
                $visits[] = [$start, $end, $from, self::until($from, $end), $change];
            }
        }

        $times = [];
        if ($visits !== []) {
            $tables = $this->store->tables($salesChannelId);
            $uses = $this->store->tableUses($salesChannelId, min(array_column($visits, 2)), max(array_column($visits, 3)), $reservationId, $now);
            foreach ($visits as [$start, $end, $from, $to, $change]) {
                $free = FreeTables::among($tables, $uses, $reservation?->tableIds() ?? [], $people, $from, $to, $now);
                $suggested = $free->suggestedIds();
                $keepsTables = $reservation !== null && $change !== null
                    && !self::hasTooFewSeats($reservation, $people)
                    && (!self::needsMore($reservation, $change, $end, $now) || ($reservation->tables !== [] && $free->missing($reservation->tableIds()) === []));
                $times[] = [
                    'startsAt' => $start->format(\DATE_ATOM),
                    'endsAt' => $end->setTimezone($timeZone)->format(\DATE_ATOM),
                    'free' => $keepsTables || $suggested !== [],
                    'suggestedTableIds' => $suggested,
                    'stillSeated' => $free->isStillSeated($suggested),
                    ...($reservation === null ? [] : ['keepsTables' => $keepsTables]),
                ];
            }
        }

        return ['timeZone' => $timeZone->getName(), ...self::openings($hours, $midnight), 'people' => $people, 'times' => $times];
    }

    /**
     * @return list<\DateTimeImmutable> in the time zone of the restaurant
     */
    private static function starts(OpeningHours $hours, \DateTimeImmutable $day, ?Reservation $reservation): array
    {
        $starts = VisitTime::starts($hours, $day);
        if ($reservation?->day === $day->format('Y-m-d') && !\in_array($reservation->startsAt->getTimestamp(), array_map(static fn (\DateTimeImmutable $start): int => $start->getTimestamp(), $starts), true)) {
            $starts[] = $day->setTimestamp($reservation->startsAt->getTimestamp());
            sort($starts);
        }

        return $starts;
    }

    /**
     * @return array{day: string, holiday: bool, services: list<array{opensAt: string, closesAt: string}>}
     */
    private static function openings(OpeningHours $hours, \DateTimeImmutable $day): array
    {
        return [
            'day' => $day->format('Y-m-d'),
            'holiday' => $hours->isHoliday($day),
            'services' => array_map(
                static fn (array $service): array => ['opensAt' => $service[0]->format(\DATE_ATOM), 'closesAt' => $service[1]->format(\DATE_ATOM)],
                $hours->ownServices($day),
            ),
        ];
    }

    /**
     * Guests without a reservation sit down now. An entry in every other respect:
     *
     * | event                                   | what happens                                          |
     * | --------------------------------------- | ----------------------------------------------------- |
     * | the same request again                  | the stored one as it is now, also when `until` has passed or the guests have left |
     * | arrives late, after `until`             | refused as over                                       |
     * | two people take one table at once       | the lock orders them, the second gets a 409           |
     * | the table is switched off meanwhile     | 409 with the free tables                              |
     * | the next reservation begins before the planned end | 409; a shorter `until` is possible         |
     * | outside the opening hours, on a holiday | refused like an entry                                 |
     *
     * @param array<array-key, mixed> $body
     *
     * @return array{array<string, mixed>, bool} the reservation, and whether this request made it
     */
    public function walkIn(string $salesChannelId, \DateTimeZone $timeZone, array $body, Context $context): array
    {
        return $this->enter($salesChannelId, $timeZone, Entry::walkIn($body, $this->clock->now()), $context);
    }

    /**
     * @return array{array<string, mixed>, bool} the reservation, and whether this request made it
     */
    public function enter(string $salesChannelId, \DateTimeZone $timeZone, Entry $entry, Context $context): array
    {
        $hours = $this->calendar->openingHours($salesChannelId, $timeZone, $entry->startsAt, $context);

        return $this->work->run($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $timeZone, $entry, $hours, $context): array {
            self::assertOn($settings);
            $now = $this->clock->now();
            // Before any rule: the answer to a repeated request must not depend on what is free now.
            $id = $this->store->idOfAttempt($salesChannelId, $entry->attemptId);
            if ($id !== null) {
                return [$this->existing($salesChannelId, $id, $settings, $now)->toArray($timeZone, $now), false];
            }

            $endsAt = $entry->endsAt ?? VisitTime::after($entry->startsAt, $settings->minutesFor($entry->people));
            $day = VisitTime::dayOf($hours, $timeZone, $entry->startsAt, $endsAt, $now);
            $tableIds = $this->take($salesChannelId, $entry->people, self::from($entry->startsAt, $now, $entry->isWalkIn), $endsAt, $now, $entry->tableIds, null);

            $id = Uuid::randomHex();
            $this->store->insert($salesChannelId, $id, $entry, $day, $endsAt, $now);
            $this->store->assign($id, $tableIds);
            if ($entry->isWalkIn) {
                $this->work->transition($id, ReservationStates::ACTION_SEAT, $context);
            }

            return [$this->existing($salesChannelId, $id, $settings, $now)->toArray($timeZone, $now), true];
        }, $context);
    }

    /**
     * @return array<string, mixed> the reservation as it is afterwards
     */
    public function step(string $salesChannelId, \DateTimeZone $timeZone, string $id, StepRequest $request, Context $context): array
    {
        $hours = $request->startsAt === null ? null : $this->calendar->openingHours($salesChannelId, $timeZone, min($request->startsAt, $this->clock->now()), $context);

        $messages = [];
        $answer = $this->work->run($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $timeZone, $id, $request, $hours, $context, &$messages): array {
            self::assertOn($settings);
            $now = $this->clock->now()->setTimezone($timeZone);
            $reservation = $this->existing($salesChannelId, $id, $settings, $now);
            $present = $reservation->toArray($timeZone, $now);
            $refusal = match (ReservationSteps::decide($reservation, $request, $now)) {
                StepDecision::Same => null,
                StepDecision::Apply => '',
                StepDecision::Changed => ReservationRefused::CHANGED,
                StepDecision::NotPossible => ReservationRefused::STEP_NOT_POSSIBLE,
                StepDecision::NotStarted => ReservationRefused::NOT_STARTED,
                StepDecision::Over => ReservationRefused::OVER,
            };
            if ($refusal === null) {
                return $present;
            }
            if ($refusal !== '') {
                throw new ReservationRefused($refusal, ['reservation' => $present]);
            }

            try {
                $this->apply($salesChannelId, $timeZone, $reservation, $request, $hours, $settings, $now, $context);
            } catch (ReservationRefused $refused) {
                throw $refused->errorCode === ReservationRefused::OVER ? new ReservationRefused(ReservationRefused::OVER, ['reservation' => $present]) : $refused;
            }
            if ($settings->sendsPush()) {
                $messages = $this->messages->afterStep($reservation, $request->step, $request->startsAt ?? $reservation->startsAt, $timeZone, $now);
            }

            return $this->existing($salesChannelId, $id, $settings, $now)->toArray($timeZone, $now);
        }, $context);
        // Only now: the change is committed and its lock released.
        $this->messages->wake($messages);

        return $answer;
    }

    private function apply(string $salesChannelId, \DateTimeZone $timeZone, Reservation $reservation, StepRequest $request, ?OpeningHours $hours, ReservationSettings $settings, \DateTimeImmutable $now, Context $context): void
    {
        $changes = match ($request->step) {
            Step::Free => ['freed_at' => $now],
            Step::Confirm => ['hold_until' => null],
            Step::Decline => ['hold_until' => null, 'cancelled_at' => $now],
            Step::Cancel => ['cancelled_at' => $now, ...($reservation->isOnline ? ['cancelled_by' => Reservation::BY_STAFF] : [])],
            Step::Restore => ['cancelled_at' => null, ...($reservation->isOnline ? ['cancelled_by' => null] : [])],
            // Seated: left there when Shopware's own state route took back "seated" after "free".
            Step::Resume, Step::Seat => ['freed_at' => null],
            Step::Change => $request->details,
            default => [],
        };
        $people = $request->details['people'] ?? $reservation->people;
        $startsAt = $request->startsAt ?? $reservation->startsAt;
        $endsAt = self::endOf($reservation, $startsAt, $people, $settings);
        // The time it has is not checked again: a holiday entered later must not keep the table fixed.
        if ($hours !== null && ReservationSteps::isNewTime($reservation, $request)) {
            $changes = [...$changes, 'day' => VisitTime::dayOf($hours, $timeZone, $startsAt, $endsAt, $now), 'starts_at' => $startsAt];
            // Half an hour before the visit can be over already. The start of the visit is always the end.
            $latest = new GuestTimes($hours, $timeZone, $settings, $now)->latestHold($startsAt);
            $latest = $latest > $now ? $latest : $startsAt;
            if ($reservation->holdUntil > $latest) {
                $changes['hold_until'] = $latest;
            }
        }
        if ($endsAt->getTimestamp() !== $reservation->endsAt->getTimestamp()) {
            $changes['ends_at'] = $endsAt;
        }

        $wanted = $request->tableIds ?? $reservation->tableIds();
        $isLateAnswer = $request->step === Step::Confirm && $reservation->state === ReservationStates::EXPIRED;
        $takesTables = match ($request->step) {
            // A request holds its tables until now, so confirming it cannot fail for them.
            Step::Confirm => $isLateAnswer || $request->tableIds !== null,
            Step::Move, Step::Restore, Step::Resume => true,
            // Past the planned end its table may have been deleted. The guests are there all the same.
            Step::Seat => $wanted !== [] || $endsAt > $now,
            Step::Change => self::needsMore($reservation, $request, $endsAt, $now),
            default => false,
        };
        // The staff can squeeze them in, but has to say so by naming the tables.
        if (self::hasTooFewSeats($reservation, $people) && $request->tableIds === null) {
            throw new ReservationRefused(
                ReservationRefused::NO_TABLE,
                $this->free($salesChannelId, $people, self::from($startsAt, $now, false, $reservation), $endsAt, $now, $reservation)->toArray(),
                'The tables of the reservation have too few seats for this number of people.',
            );
        }
        if ($takesTables) {
            $this->store->assign($reservation->id, $this->take(
                $salesChannelId,
                $people,
                self::from($startsAt, $now, $request->step === Step::Seat, $reservation),
                $endsAt,
                $now,
                $wanted,
                $reservation,
                ($isLateAnswer || \in_array($request->step, [Step::Restore, Step::Resume], true)) && $request->tableIds === null,
                $request->step === Step::Resume,
            ));
        }
        $this->store->update($reservation->id, $request->step, $changes, $now);

        $transition = $request->step->transition($reservation->state);
        if ($transition !== null) {
            $this->work->transition($reservation->id, $transition, $context);
        } elseif (\in_array($request->step, [Step::Free, Step::Resume], true)) {
            $source = $context->getSource();
            $this->store->noteInHistory(
                $reservation->id,
                $request->step,
                $source instanceof AdminApiSource ? $source->getUserId() : null,
                $source instanceof AdminApiSource ? $source->getIntegrationId() : null,
                $now,
            );
        }
    }

    /**
     * Whether a change needs its tables for more than the reservation has them: a new phone number
     * must not fail because the table was given away after the planned end.
     */
    private static function needsMore(Reservation $reservation, StepRequest $change, \DateTimeImmutable $endsAt, \DateTimeImmutable $now): bool
    {
        return ReservationSteps::isNewTime($reservation, $change)
            || !ReservationSteps::isAt($reservation, $change->tableIds)
            || $endsAt > max($reservation->endsAt, $now);
    }

    /**
     * Whether more people than before have too few seats at the tables of the reservation.
     */
    private static function hasTooFewSeats(Reservation $reservation, int $people): bool
    {
        return $people > $reservation->people && $people > $reservation->seats();
    }

    /**
     * From when on a visit needs its tables: guests who sit down, or already sit, from now on, all
     * others from the start. Never in the past.
     */
    private static function from(\DateTimeImmutable $startsAt, \DateTimeImmutable $now, bool $isSeat = false, ?Reservation $reservation = null): \DateTimeImmutable
    {
        return $isSeat || $reservation?->state === ReservationStates::SEATED ? $now : max($startsAt, $now);
    }

    /**
     * The tables for a visit, or the refusal that names the free ones. Only under the lock.
     *
     * @param list<string>|null $wanted    null = the best one
     * @param bool              $needsSeats the tables the reservation has left must be enough for its people
     * @param bool              $onlyEmpty  see FreeTables::among()
     *
     * @return non-empty-list<string>
     */
    private function take(string $salesChannelId, int $people, \DateTimeImmutable $from, \DateTimeImmutable $endsAt, \DateTimeImmutable $now, ?array $wanted, ?Reservation $reservation, bool $needsSeats = false, bool $onlyEmpty = false): array
    {
        $free = $this->free($salesChannelId, $people, $from, $endsAt, $now, $reservation, $onlyEmpty);
        $tableIds = $wanted ?? $free->suggestedIds();
        $missing = $free->missing($tableIds);
        if ($tableIds === [] || $missing !== []) {
            throw $wanted === null
                ? new ReservationRefused(ReservationRefused::NO_TABLE, $free->toArray())
                : new ReservationRefused(ReservationRefused::TABLE_TAKEN, ['tableIds' => $missing, ...$free->toArray()]);
        }

        if ($needsSeats && $reservation !== null && $reservation->seats() < $people) {
            throw new ReservationRefused(
                ReservationRefused::TABLE_TAKEN,
                ['tableIds' => [], ...$free->toArray()],
                'The tables that are left of the reservation have too few seats for its people.',
            );
        }

        return $tableIds;
    }

    private function free(string $salesChannelId, int $people, \DateTimeImmutable $from, \DateTimeImmutable $endsAt, \DateTimeImmutable $now, ?Reservation $reservation, bool $onlyEmpty = false): FreeTables
    {
        $to = self::until($from, $endsAt);

        return FreeTables::among(
            $this->store->tables($salesChannelId),
            $this->store->tableUses($salesChannelId, $from, $to, $reservation?->id, $now),
            $reservation?->tableIds() ?? [],
            $people,
            $from,
            $to,
            $now,
            $onlyEmpty,
        );
    }

    /**
     * Until when a visit needs its tables. Past the planned end it is about this moment only.
     */
    private static function until(\DateTimeImmutable $from, \DateTimeImmutable $endsAt): \DateTimeImmutable
    {
        return max($endsAt, VisitTime::after($from, 1));
    }

    private function existing(string $salesChannelId, string $id, ReservationSettings $settings, \DateTimeImmutable $now): Reservation
    {
        return $this->store->find($salesChannelId, $id, $settings->keptSince($now), $now) ?? throw new ReservationRefused(ReservationRefused::NOT_FOUND);
    }

    private function settingsWhenOn(string $salesChannelId): ReservationSettings
    {
        $settings = $this->store->settings($salesChannelId);
        self::assertOn($settings);

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(string $salesChannelId, ReservationSettings $settings): array
    {
        $upcoming = $this->store->upcoming($salesChannelId, $this->clock->now());
        $rooms = $this->store->rooms($salesChannelId);
        foreach ($rooms as $room => ['tables' => $tables]) {
            foreach ($tables as $table => ['id' => $id]) {
                $rooms[$room]['tables'][$table]['upcoming'] = $upcoming[$id] ?? 0;
            }
        }

        return ['revision' => $settings->tablesRevision, 'rooms' => $rooms];
    }

    private static function assertOn(ReservationSettings $settings): void
    {
        if (!$settings->isOn()) {
            throw new ReservationRefused(ReservationRefused::OFF);
        }
    }

    /**
     * Another number of people takes the length of today's settings. Else it stays what it was when
     * the reservation was entered.
     */
    private static function endOf(Reservation $reservation, \DateTimeImmutable $startsAt, int $people, ReservationSettings $settings): \DateTimeImmutable
    {
        if ($people !== $reservation->people) {
            return VisitTime::after($startsAt, $settings->minutesFor($people));
        }

        return $startsAt->setTimestamp($startsAt->getTimestamp() + $reservation->endsAt->getTimestamp() - $reservation->startsAt->getTimestamp());
    }
}
