<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use Psr\Clock\ClockInterface;
use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Reservation\Deletion\DeleteOldReservationsTask;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Symfony\Component\Clock\NativeClock;

/**
 * The reservation book of a restaurant. Everything that takes a table (a new entry, a move, a
 * change, a seat after a no-show or at other tables) and everything that changes tables runs in
 * ReservationStore::locked(), so "is it free" and the write are one step.
 *
 * When a reservation takes its tables: TableUse. Only the part of a visit that is still to come
 * counts: a table freed ten minutes ago can go to guests who came five minutes ago.
 *
 * Answers are arrays in the shape of the README.
 */
final readonly class ReservationBook
{
    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(
        private ReservationStore $store,
        private RestaurantCalendar $calendar,
        private StateMachineRegistry $stateMachine,
        private DeferredEvents $events,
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
        $this->store->locked($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $body, $now): void {
            $this->store->writeSettings($salesChannelId, $settings->with($body), $now);
        }, $now);
        // An update of the plugin that runs with the old container does not register new tasks. Then
        // nothing would ever delete the guest data that is entered from now on. Not with
        // Shopware's TaskRegistry: it puts off every queued task of the shop.
        if (\array_key_exists('reservations', $body)) {
            $this->store->schedule(DeleteOldReservationsTask::class, $now);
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
            $day = $first->modify('+' . $index . ' days');
            $days[] = [
                'day' => $day->format('Y-m-d'),
                'holiday' => $hours->isHoliday($day),
                'services' => array_map(
                    static fn (array $service): array => ['opensAt' => $service[0]->format(\DATE_ATOM), 'closesAt' => $service[1]->format(\DATE_ATOM)],
                    $hours->services($day),
                ),
            ];
        }

        return [
            'timeZone' => $timeZone->getName(),
            'days' => $days,
            'reservations' => array_map(
                static fn (Reservation $reservation): array => $reservation->toArray($timeZone, $now),
                $this->store->ofDays($salesChannelId, $from, $first->modify('+' . ($count - 1) . ' days')->format('Y-m-d'), $settings->keptSince($now)),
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
            : self::after($start, $settings->minutesFor($people));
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
     * @return array{array<string, mixed>, bool} the reservation, and whether this request made it
     */
    public function enter(string $salesChannelId, \DateTimeZone $timeZone, Entry $entry, Context $context): array
    {
        $hours = $this->calendar->openingHours($salesChannelId, $timeZone, $entry->startsAt, $context);

        return $this->store->locked($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $timeZone, $entry, $hours): array {
            self::assertOn($settings);
            $now = $this->clock->now();
            // Before any rule: the answer to a repeated request must not depend on what is free now.
            $id = $this->store->idOfAttempt($salesChannelId, $entry->attemptId);
            if ($id !== null) {
                return [$this->existing($salesChannelId, $id, $settings, $now)->toArray($timeZone, $now), false];
            }

            $endsAt = self::after($entry->startsAt, $settings->minutesFor($entry->people));
            $day = VisitTime::dayOf($hours, $timeZone, $entry->startsAt, $endsAt, $now);
            $tableIds = $this->take($salesChannelId, $entry->people, self::from($entry->startsAt, $now), $endsAt, $now, $entry->tableIds, null);

            $id = Uuid::randomHex();
            $this->store->insert($salesChannelId, $id, $entry, $day, $endsAt, $now);
            $this->store->assign($id, $tableIds);

            return [$this->existing($salesChannelId, $id, $settings, $now)->toArray($timeZone, $now), true];
        });
    }

    /**
     * @return array<string, mixed> the reservation as it is afterwards
     */
    public function step(string $salesChannelId, \DateTimeZone $timeZone, string $id, StepRequest $request, Context $context): array
    {
        $hours = $request->startsAt === null ? null : $this->calendar->openingHours($salesChannelId, $timeZone, $request->startsAt, $context);

        try {
            $answer = $this->store->locked($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $timeZone, $id, $request, $hours, $context): array {
                self::assertOn($settings);
                $now = $this->clock->now();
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

                return $this->existing($salesChannelId, $id, $settings, $now)->toArray($timeZone, $now);
            });
        } catch (\Throwable $exception) {
            $this->events->drop();

            throw $exception;
        }
        // In the scope in which Shopware dispatches them: whoever listens may write with it.
        $context->scope(Context::SYSTEM_SCOPE, function (): void {
            $this->events->release();
        });

        return $answer;
    }

    private function apply(string $salesChannelId, \DateTimeZone $timeZone, Reservation $reservation, StepRequest $request, ?OpeningHours $hours, ReservationSettings $settings, \DateTimeImmutable $now, Context $context): void
    {
        $changes = match ($request->step) {
            Step::Free => ['freed_at' => $now],
            Step::Cancel => ['cancelled_at' => $now],
            Step::Change => $request->details,
            default => [],
        };
        $people = $request->details['people'] ?? $reservation->people;
        $startsAt = $request->startsAt ?? $reservation->startsAt;
        $endsAt = self::endOf($reservation, $startsAt, $people, $settings);
        // The time it has is not checked again: a holiday entered later must not keep the table fixed.
        if ($hours !== null && ReservationSteps::isNewTime($reservation, $request)) {
            $changes = [...$changes, 'day' => VisitTime::dayOf($hours, $timeZone, $startsAt, $endsAt, $now), 'starts_at' => $startsAt];
        }
        if ($endsAt->getTimestamp() !== $reservation->endsAt->getTimestamp()) {
            $changes['ends_at'] = $endsAt;
        }

        $wanted = $request->tableIds ?? $reservation->tableIds();
        $takesTables = match ($request->step) {
            Step::Move => true,
            // Past the planned end its table may have been deleted. The guests are there all the same.
            Step::Seat => $wanted !== [] || $endsAt > $now,
            // Only for more than it has: a new phone number must not fail because the table was
            // given away after the planned end.
            Step::Change => ReservationSteps::isNewTime($reservation, $request)
                || !ReservationSteps::isAt($reservation, $request->tableIds)
                || $endsAt > max($reservation->endsAt, $now),
            default => false,
        };
        // The staff can squeeze them in, but has to say so by naming the tables.
        if ($people > $reservation->people && $people > $reservation->seats() && $request->tableIds === null) {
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
            ));
        }
        $this->store->update($reservation->id, $request->step, $changes, $now);

        $transition = $request->step->transition($reservation->state);
        if ($transition !== null) {
            $this->stateMachine->transition(new Transition(ReservationDefinition::ENTITY_NAME, $reservation->id, $transition, 'stateId'), $context);
        }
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
     * @param list<string>|null $wanted null = the best one
     *
     * @return non-empty-list<string>
     */
    private function take(string $salesChannelId, int $people, \DateTimeImmutable $from, \DateTimeImmutable $endsAt, \DateTimeImmutable $now, ?array $wanted, ?Reservation $reservation): array
    {
        $free = $this->free($salesChannelId, $people, $from, $endsAt, $now, $reservation);
        $tableIds = $wanted ?? $free->suggestedIds();
        $missing = $free->missing($tableIds);
        if ($tableIds === [] || $missing !== []) {
            throw $wanted === null
                ? new ReservationRefused(ReservationRefused::NO_TABLE, $free->toArray())
                : new ReservationRefused(ReservationRefused::TABLE_TAKEN, ['tableIds' => $missing, ...$free->toArray()]);
        }

        return $tableIds;
    }

    private function free(string $salesChannelId, int $people, \DateTimeImmutable $from, \DateTimeImmutable $endsAt, \DateTimeImmutable $now, ?Reservation $reservation): FreeTables
    {
        // Past the planned end it is about this moment only.
        $to = max($endsAt, self::after($from, 1));

        return FreeTables::among(
            $this->store->tables($salesChannelId),
            $this->store->tableUses($salesChannelId, $from, $to, $reservation?->id),
            $reservation?->tableIds() ?? [],
            $people,
            $from,
            $to,
            $now,
        );
    }

    private function existing(string $salesChannelId, string $id, ReservationSettings $settings, \DateTimeImmutable $now): Reservation
    {
        return $this->store->find($salesChannelId, $id, $settings->keptSince($now)) ?? throw new ReservationRefused(ReservationRefused::NOT_FOUND);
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
            return self::after($startsAt, $settings->minutesFor($people));
        }

        return $startsAt->setTimestamp($startsAt->getTimestamp() + $reservation->endsAt->getTimestamp() - $reservation->startsAt->getTimestamp());
    }

    /**
     * Real minutes, also over a clock change.
     */
    private static function after(\DateTimeImmutable $startsAt, int $minutes): \DateTimeImmutable
    {
        return $startsAt->setTimestamp($startsAt->getTimestamp() + 60 * $minutes);
    }
}
