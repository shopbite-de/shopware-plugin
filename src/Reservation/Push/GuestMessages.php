<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Psr\Log\LoggerInterface;
use ShopBite\Reservation\Reservation;
use ShopBite\Reservation\ReservationStates;
use ShopBite\Reservation\Step;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Plans the messages to the devices of a guest, by the table "planned" in PushPlan. Planning is a few
 * rows in the transaction of the step, so a step that is rolled back tells nobody. After the commit
 * wake() tells the queue; when that fails, the scheduled task finds the rows (PushRounds). The staff
 * never waits for a push service.
 */
final readonly class GuestMessages
{
    /** The answer to a request is given once. Only a restore can say `confirmed` again. */
    private const int ONCE = 0;

    /** Longer ones are up to the scheduled task: not every queue can wait. */
    private const int MAX_DELAY_SECONDS = 900;

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private PushStore $store, private MessageBusInterface $bus, private LoggerInterface $logger)
    {
    }

    /**
     * What a step of the staff leads to. Only under the lock, after the step is written.
     *
     * @param Reservation $reservation as it was before the step
     *
     * @return list<string> the messages that are due, for wake()
     */
    public function afterStep(Reservation $reservation, Step $step, \DateTimeImmutable $startsAt, \DateTimeZone $timeZone, \DateTimeImmutable $now): array
    {
        if ($step === Step::Cancel || $step === Step::Restore) {
            return $this->afterCancelOrRestore($reservation, $step, $timeZone, $now);
        }
        $isMoved = $startsAt->getTimestamp() !== $reservation->startsAt->getTimestamp();
        $state = match ($step) {
            Step::Confirm => ReservationStates::CONFIRMED,
            Step::Decline => ReservationStates::DECLINED,
            Step::Move, Step::Change => $isMoved ? $reservation->state : null,
            default => null,
        };
        if ($state === null) {
            return [];
        }

        $due = [];
        foreach ($this->store->subscriptionIds($reservation->id) as $subscriptionId) {
            if ($isMoved) {
                $this->store->unplanMoved($subscriptionId);
            }
            $due[] = match (true) {
                $isMoved => $this->store->plan($subscriptionId, PushKind::Moved, $reservation->revision + 1, $startsAt, $now, $now),
                $state === ReservationStates::CONFIRMED => $this->store->plan($subscriptionId, PushKind::Confirmed, self::ONCE, $startsAt, $now, $now),
                default => $this->store->plan($subscriptionId, PushKind::Declined, self::ONCE, $startsAt, $now, $now),
            };
            if ($state === ReservationStates::CONFIRMED) {
                $this->remind($subscriptionId, $startsAt, $timeZone, $now);
            }
        }

        return array_values(array_filter($due, static fn (?string $id): bool => $id !== null));
    }

    /**
     * By the table "known" in PushPlan.
     *
     * @return list<string>
     */
    private function afterCancelOrRestore(Reservation $reservation, Step $step, \DateTimeZone $timeZone, \DateTimeImmutable $now): array
    {
        $startsAt = $reservation->startsAt;
        $due = [];
        foreach ($this->store->subscriptionIds($reservation->id) as $subscriptionId) {
            $this->store->unplanAnswers($subscriptionId);
            if ($step === Step::Restore && $reservation->cancelledBy === Reservation::BY_GUEST) {
                $this->store->plan($subscriptionId, PushKind::Cancelled, $reservation->revision, $startsAt, $now, $now, true);
            }
            $known = $this->store->lastHeard($subscriptionId);
            $kind = match (true) {
                $step === Step::Cancel => $known?->kind === PushKind::Cancelled ? null : PushKind::Cancelled,
                $known === null, $known->kind === PushKind::Cancelled, !$known->isConfirmed => PushKind::Confirmed,
                $known->startsAt->getTimestamp() !== $startsAt->getTimestamp() => PushKind::Moved,
                default => null,
            };
            if ($kind !== null) {
                $due[] = $this->store->plan($subscriptionId, $kind, $reservation->revision + 1, $startsAt, $now, $now);
            }
            if ($step === Step::Restore) {
                $this->remind($subscriptionId, $startsAt, $timeZone, $now);
            }
        }

        return array_values(array_filter($due, static fn (?string $id): bool => $id !== null));
    }

    /**
     * A device has subscribed. Only under the lock.
     */
    public function afterSubscription(string $subscriptionId, Reservation $reservation, \DateTimeZone $timeZone, \DateTimeImmutable $now): void
    {
        if ($reservation->state === ReservationStates::CONFIRMED) {
            $this->store->plan($subscriptionId, PushKind::Confirmed, self::ONCE, $reservation->startsAt, $now, $now, true);
            $this->remind($subscriptionId, $reservation->startsAt, $timeZone, $now);
        }
    }

    /**
     * Only after the commit. Never fails: what the queue does not take is found by the scheduled task.
     *
     * @param list<string> $messageIds
     */
    public function wake(array $messageIds, int $afterSeconds = 0): void
    {
        if ($messageIds === [] || $afterSeconds > self::MAX_DELAY_SECONDS) {
            return;
        }

        try {
            foreach ($messageIds as $id) {
                // A second more: the queue counts from another moment than the row.
                $this->bus->dispatch(new PushMessageDue($id), $afterSeconds === 0 ? [] : [new DelayStamp(1000 * ($afterSeconds + 1))]);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Messages to guests about their table could not be queued. The scheduled task sends them.', ['exception' => $exception::class]);
        }
    }

    /**
     * Those that are there stay: one that is due waits for the scheduled task, and one for another start
     * is not right any more when it is due.
     */
    private function remind(string $subscriptionId, \DateTimeImmutable $startsAt, \DateTimeZone $timeZone, \DateTimeImmutable $now): void
    {
        foreach (PushPlan::reminders($startsAt, $timeZone, $now) as [$kind, $dueAt]) {
            $this->store->plan($subscriptionId, $kind, $startsAt->getTimestamp(), $startsAt, $dueAt, $now);
        }
    }
}
