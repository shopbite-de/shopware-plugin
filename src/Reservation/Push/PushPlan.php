<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use ShopBite\Reservation\ReservationStates;

/**
 * States and events of the messages to the devices of a guest. Change these tables first, then
 * PushWalkTest, then the code.
 *
 * **Planned**, in the transaction of the step, for each device that has subscribed by then:
 *
 * | event                                         | planned                                                 |
 * | --------------------------------------------- | ------------------------------------------------------- |
 * | the staff confirms, also late                 | `confirmed` now, and both reminders                     |
 * | the staff declines                            | `declined` now                                          |
 * | another start of a confirmed one (move, change) | `moved` now; both reminders for the new start, those for the old one are not right any more |
 * | another start of a requested one              | `moved` now, which says that it is still requested      |
 * | other tables, people, name, phone or note     | nothing                                                 |
 * | the staff cancels (only a confirmed one can be) | `cancelled` now, unless the guest knows it              |
 * | the staff restores a cancelled one            | both reminders, if they are not there, and the one answer that is missing, see below |
 * | a device subscribes to a confirmed one        | both reminders; no `confirmed`, the guest sees it on the page |
 * | the same device again, with another language or other keys | what is planned stays, also a reminder that is due |
 * | a device subscribes to a requested or expired one | nothing yet                                         |
 * | cancelled by the guest, expired, seated, no-show, freed | nothing; what is planned is looked at when it is due |
 * | the setting is switched off, or the reservations | every subscription is deleted, with everything planned |
 *
 * A request (`requested`, `expired`) has no step "cancel" (ReservationSteps): the staff declines it, and
 * that is `declined`.
 *
 * **Known.** Cancel and restore first take back every answer that is not out. Then they compare how the table
 * stands with what the device knows, which is the last message that was claimed for it
 * (a reminder says that the table stands, too):
 *
 * | the device knows                                | cancelled by the staff | restored by the staff        |
 * | ----------------------------------------------- | ---------------------- | ---------------------------- |
 * | `cancelled`, or the guest has cancelled it      | nothing                | `confirmed`, with the time of now |
 * | nothing, or only `moved` of the request         | `cancelled`            | `confirmed`, with the time of now |
 * | `confirmed` or a reminder, with the present time | `cancelled`           | nothing                      |
 * | the same with another time (moved since)        | `cancelled`            | `moved`                      |
 *
 * So from "confirmed" on a guest gets:
 *
 * | events                                                    | messages                        |
 * | --------------------------------------------------------- | ------------------------------- |
 * | cancelled, restored before it is out                      | none                            |
 * | cancelled, out, restored                                  | `cancelled`, `confirmed`        |
 * | the same twice                                            | both twice                      |
 * | cancelled, out, restored and cancelled again before it is out | `cancelled`                 |
 * | moved and cancelled before either is out                  | `cancelled`                     |
 * | moved, cancelled and restored before any is out           | `moved`                         |
 * | moved, cancelled, out, restored                           | `cancelled`, `confirmed` with the new time |
 * | cancelled by the guest, restored by the staff             | `confirmed`: nobody has told them that they are expected again |
 * | the same, and cancelled by the staff before it is out     | none                            |
 *
 * A reminder is planned only while its moment is to come. So a table confirmed (moved, restored,
 * subscribed to) less than 24 hours ahead gets only the second one, less than 2 hours ahead none.
 *
 * **Due.** Whoever claims the message first looks at the reservation as it is
 * then, and sends the message or deletes it:
 *
 * | message        | sent while the reservation is | and                                                 |
 * | -------------- | ----------------------------- | --------------------------------------------------- |
 * | `confirmed`    | confirmed                     | the visit has not begun; it has the day and time of now |
 * | `declined`     | declined                      | the visit would not have begun                      |
 * | `moved`        | requested or confirmed        | the visit has not begun, and its start is the one of the message |
 * | `cancelled`    | cancelled                     | the visit would not have begun                      |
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
 * - An administrator changes the state with Shopware's own route, also to `cancelled`: nothing is
 *   planned. What is planned already is held against the new state.
 * - The push service asks to wait for `cancelled`, and the staff restores meanwhile: it is taken back.
 *   Was it just being sent, then `confirmed` follows, also when it has not arrived.
 * - Two workers send two answers of one table at once: for a phone that is off the older one can come
 *   second and replace the newer. `sentAt` does not help there, the older one is all that is left.
 * - The push service asks to wait (429, or 503 with Retry-After): the message is open again until
 *   then, if it is still right then, MAX_ATTEMPTS times in all.
 * - There was no connection (no address, refused, no TLS): nothing was sent, so it is open again after
 *   PushAnswer::WAITS, as often. Every other failure is final, also 500, 502, 503 without Retry-After
 *   and an answer that does not come: the message may have been taken, and rather none than two. A
 *   refusal (400, 401, 403, 413) is final too, because the same message would be refused again; it is an
 *   error in the log, the others are warnings.
 * - The push service does not know the device any more (404, 410): the subscription is deleted.
 * - The visit is over, or it was declined and the guest has been told: the subscription is deleted.
 *
 * **Waiting** for a phone that is off. The push service keeps one message for each topic: a newer one
 * replaces it, with its own time to live (RFC 8030). So a message may only replace what it makes
 * superfluous. Answers (`confirmed`, `declined`, `moved`, `cancelled`) share one topic, reminders another:
 *
 * | waits       | comes       | what becomes of the first                                          |
 * | ----------- | ----------- | ------------------------------------------------------------------ |
 * | `confirmed` | `moved`     | replaced: `moved` has the new time and the state confirmed          |
 * | `moved`     | `confirmed` | replaced: `confirmed` has the new time                              |
 * | `moved`     | `moved`     | replaced: only the last time counts                                 |
 * | `moved`     | `declined`  | replaced: nobody is expected any more                               |
 * | `confirmed`, `moved` | `cancelled` | replaced: nobody is expected any more                     |
 * | `cancelled` | `confirmed` | replaced: the table stands                                         |
 * | `confirmed`, `moved` | a reminder | stays: it lives until the visit, the reminder half an hour  |
 * | a reminder  | a reminder  | replaced: the older one is for an old start, or over                |
 * | a reminder  | an answer   | stays, for half an hour at most, and may name the old time or a cancelled table. The service worker tells by `sentAt` which one is newer |
 * | any         | the guest cancels | stays: no message says so, the guest knows                   |
 *
 * Answers live until the visit begins. When the newer one is over first, because the visit was moved
 * to an earlier time, the visit has begun and the older one would have been wrong.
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
     * The table "due".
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
            PushKind::Cancelled => $state === ReservationStates::CANCELLED,
            PushKind::Moved => $isSameStart && \in_array($state, [ReservationStates::REQUESTED, ReservationStates::CONFIRMED], true),
            PushKind::ReminderDay, PushKind::ReminderHours => $isSameStart && $state === ReservationStates::CONFIRMED && $now < $validUntil,
        };
    }
}
