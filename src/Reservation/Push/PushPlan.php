<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use ShopBite\Reservation\ReservationStates;

/**
 * States and events of the messages to the devices of a guest. Change these tables first, then
 * PushWalkTest, then the code.
 *
 * What is planned, in the transaction of the step, for each device that has subscribed by then:
 *
 * | event                                         | planned                                                 |
 * | --------------------------------------------- | ------------------------------------------------------- |
 * | the staff confirms, also late                 | `confirmed` now, and both reminders                     |
 * | the staff declines                            | `declined` now                                          |
 * | another start of a confirmed one (move, change) | `moved` now; both reminders anew for the new start, the old ones are gone |
 * | another start of a requested one              | `moved` now, which says that it is still requested      |
 * | other tables, people, name, phone or note     | nothing                                                 |
 * | the staff restores a cancelled one            | both reminders anew; `confirmed` only for a device that has never heard it |
 * | a device subscribes to a confirmed one        | both reminders; no `confirmed`, the guest sees it on the page |
 * | a device subscribes to a requested or expired one | nothing yet                                         |
 * | cancelled by the guest or the staff, expired, seated, no-show, freed | nothing; what is planned is looked at when it is due |
 * | the setting is switched off, or the reservations | every subscription is deleted, with everything planned |
 *
 * A reminder is planned only while its moment is to come. So a table confirmed (moved, restored,
 * subscribed to) less than 24 hours ahead gets only the second one, less than 2 hours ahead none.
 *
 * What happens when it is due. Whoever claims the message first looks at the reservation as it is
 * then, and sends the message or deletes it:
 *
 * | message        | sent while the reservation is | and                                                 |
 * | -------------- | ----------------------------- | --------------------------------------------------- |
 * | `confirmed`    | confirmed                     | the visit has not begun; it has the day and time of now |
 * | `declined`     | declined                      | the visit would not have begun                      |
 * | `moved`        | requested or confirmed        | the visit has not begun, and its start is the one of the message |
 * | both reminders | confirmed                     | the start is the one of the message, and it is not later than LATE_MINUTES after its moment |
 *
 * - The worker stands still and comes back: an answer is still sent until the visit begins, a
 *   reminder only within LATE_MINUTES. The 24 hour one is dropped then, and so is the 2 hour one.
 * - Two workers, or the queue delivers twice: the claim is one UPDATE, the second one finds nothing.
 * - A worker dies after the claim: the message is lost. At most once counts more than at least once.
 * - Cancelled and restored before the moment of a reminder: it is sent. Cancelled at that moment and
 *   restored later: it is not made up for.
 * - Moved twice before the first message is out: only the last one is sent.
 * - Moved and confirmed before either is out: both are sent, with the same day and time.
 * - An administrator changes the state with Shopware's own route: nothing is planned. What is planned
 *   already is held against the new state.
 * - The push service asks to wait (429, or 503 with Retry-After): the message is open again until
 *   then, if it is still right then, MAX_ATTEMPTS times in all. Every other failure is final.
 * - The push service does not know the device any more (404, 410): the subscription is deleted.
 * - The visit is over, or it was declined and the guest has been told: the subscription is deleted.
 *
 * "24 hours before" is the same time of the clock on the day before: a guest thinks "tomorrow at
 * seven". Over a clock change these are 23 or 25 hours. "2 hours before" are two real hours.
 */
final readonly class PushPlan
{
    /** The scheduled task looks every five minutes, and the queue may be busy. */
    public const int LATE_MINUTES = 30;

    public const int MAX_ATTEMPTS = 5;

    /**
     * The reminders that are to come.
     *
     * @return list<array{PushKind, \DateTimeImmutable}>
     */
    public static function reminders(\DateTimeImmutable $startsAt, \DateTimeZone $timeZone, \DateTimeImmutable $now): array
    {
        $moments = [
            [PushKind::ReminderDay, $startsAt->setTimezone($timeZone)->modify('-1 day')],
            [PushKind::ReminderHours, $startsAt->setTimestamp($startsAt->getTimestamp() - 7200)],
        ];

        return array_values(array_filter($moments, static fn (array $reminder): bool => $reminder[1] > $now));
    }

    /**
     * From when on the message is not right any more, whatever becomes of the reservation.
     */
    public static function validUntil(PushKind $kind, \DateTimeImmutable $dueAt, \DateTimeImmutable $startsAt): \DateTimeImmutable
    {
        return \in_array($kind, PushKind::REMINDERS, true)
            ? min($startsAt, $dueAt->setTimestamp($dueAt->getTimestamp() + 60 * self::LATE_MINUTES))
            : $startsAt;
    }

    /**
     * The second table.
     *
     * @param \DateTimeImmutable $plannedFor the start of the visit when the message was planned
     * @param string             $state      of the reservation as it is now, a request past its hold time is expired
     * @param \DateTimeImmutable $startsAt   of the reservation as it is now
     */
    public static function isStillRight(PushKind $kind, \DateTimeImmutable $plannedFor, \DateTimeImmutable $validUntil, string $state, \DateTimeImmutable $startsAt, \DateTimeImmutable $now): bool
    {
        $isSameStart = $plannedFor->getTimestamp() === $startsAt->getTimestamp();

        return $now < $startsAt && match ($kind) {
            PushKind::Confirmed => $state === ReservationStates::CONFIRMED,
            PushKind::Declined => $state === ReservationStates::DECLINED,
            PushKind::Moved => $isSameStart && \in_array($state, [ReservationStates::REQUESTED, ReservationStates::CONFIRMED], true),
            PushKind::ReminderDay, PushKind::ReminderHours => $isSameStart && $state === ReservationStates::CONFIRMED && $now < $validUntil,
        };
    }
}
