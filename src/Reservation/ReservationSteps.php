<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * States and events of a reservation. Change this table first, then ReservationStepsTest, then
 * decide(); the README shows the same table to the clients.
 *
 * | step    | confirmed                    | seated          | seated, freed | no_show                    | cancelled |
 * | ------- | ---------------------------- | --------------- | ------------- | -------------------------- | --------- |
 * | cancel  | cancelled                    | 409             | 409           | 409                        | same      |
 * | seat    | seated, if tables are free   | same, at other tables 409 (that is a move) | same, at other tables 409 | seated, if tables are free; after the planned end over | 409 |
 * | no-show | no_show, before the start 409 | confirmed again | 409           | same                       | 409       |
 * | free    | 409                          | freed           | same          | 409                        | 409       |
 * | move    | time and tables              | tables, not time | 409          | 409                        | 409       |
 * | change  | people, name, phone, note, time and tables | the same without time | 409 | 409         | 409       |
 * | restore | 409                          | 409             | 409           | 409                        | confirmed, if tables are free; after the planned end over |
 * | resume  | 409                          | same, at other tables 409 | seated and not freed, if tables are free; after the day of the visit over | 409 | 409 |
 *
 * What a guest has asked for online is in one of three more states until the staff confirms it. Every
 * step that is missing here is 409 for all three ("confirm first"), and "confirm" and "decline" are
 * 409 for the states above, except that "confirm" of what is confirmed is the same:
 *
 * | step    | requested (its hold time runs) | expired (nobody answered in time)                | declined |
 * | ------- | ------------------------------ | ------------------------------------------------ | -------- |
 * | confirm | confirmed; the tables are held already, others have to be free | the late answer: confirmed, if tables are free; from the start of the visit on 409 | 409 |
 * | decline | declined                       | declined; from the start of the visit on 409     | same     |
 * | move    | time and tables, stays requested | 409                                            | 409      |
 * | change  | people, name, phone, note, time and tables, stays requested | 409                 | 409      |
 *
 * What happens without the staff. Only the lock orders it, the guest names no revision:
 *
 * | event                              | requested | expired | confirmed | declined, cancelled | seated, no_show |
 * | ---------------------------------- | --------- | ------- | --------- | ------------------- | --------------- |
 * | the guest cancels (guestCancels()) | cancelled | cancelled | cancelled | same              | 409             |
 * | the same from the start of the visit on | 409  | 409     | 409       | same                | 409             |
 * | the hold time ends                 | expired   | same    | nothing   | nothing             | nothing         |
 * | the guest's request comes again    | the stored one as it is now, in every state                         |||||
 * | the setting goes back to `book`    | nothing: the staff still answers, the guest still sees and cancels it; only new requests are off |||||
 * | the setting is `off`               | nothing is changed, but every route says it is off, for the staff and the guest |||||
 *
 * - The end of the hold time is stored with the request and compared on every read. So `requested`
 *   here always means that it still runs, and nothing waits for the scheduled task, which only
 *   writes the state `expired` down. That is no step of a person: it leaves the revision as it is,
 *   and an answer that was on its way when the time ran out is a late answer, not a 409 changed.
 * - Two people answer at once, or one answers while the guest cancels: the lock orders them. A
 *   cancelled request stays cancelled, because the answer of the staff then meets row 2 below.
 * - A cancelled request can be restored like every other reservation. It is confirmed then: nobody
 *   but the staff can do that.
 *
 * Restore and resume take back a tap on "cancel" and "free". The day of the visit lasts to midnight,
 * or to the planned end when that is later. After the planned end nobody needs the table of a
 * cancelled visit any more, but guests whose table was freed by mistake may still sit there. Both
 * (and the late answer to a request) need as many seats as people at the tables that are left, unless the staff names the tables: a
 * deleted table is gone from the reservation without a trace. A resume also needs tables where
 * nobody else stays past the planned end. "Seat" after a no-show asks for neither, so guests who
 * were squeezed in sit down with one tap.
 *
 * The planned end refuses nothing else: guests who stay longer can still be moved, seated (the tap
 * was forgotten) or freed.
 *
 * An entry of the staff starts as confirmed. The clock changes no state but `requested`: a confirmed reservation
 * whose time is over simply ends, and nobody becomes a no-show by itself. Holidays and opening
 * hours entered later change nothing either, the reservations stay in the list of their day.
 *
 * Every step names the revision the staff saw. First match, top down:
 *
 * | # | the request                                                   | decision                     |
 * | - | ------------------------------------------------------------- | ---------------------------- |
 * | 1 | what it asks for is already so ("same" above; a move or change to what the reservation has; a no-show that took back "seated", or a restore, sent again) | the present reservation, nothing is written |
 * | 2 | the revision is not the present one                           | 409 changed                  |
 * | 3 | else                                                          | the table above              |
 *
 * - Lost answer: the same request again meets row 1.
 * - Two people at once: the lock orders them. Both want the same: row 1. Else the second meets row 2
 *   and sees what the first one did.
 * - Late: a request that arrives after others have changed the reservation meets row 2, so it can
 *   never undo a newer step. The state alone would not show that (confirmed, seated, confirmed).
 * - Before the start nobody can be missing, but a wrong tap on "seat" can be taken back at any time.
 * - "Seated" is only undone while the table is not freed. After that the visit is over, unless it is
 *   resumed.
 * - A cancel that arrives late, after somebody has restored the reservation, meets row 2.
 * - Deleted meanwhile (its deletion period is over): there is no reservation to decide about, 404.
 * - Its table switched off meanwhile: it keeps it. Deleted meanwhile, or given to others: 409 with
 *   the free tables, and nothing is written.
 *
 * What takes a table (a late answer, a move, a change, a seat, a restore, a resume) is checked after this, in the same transaction
 * (ReservationBook, TableUse). possible() names no step that is refused for state or time here.
 */
final readonly class ReservationSteps
{
    /**
     * @param \DateTimeImmutable $now in the time zone of the restaurant
     */
    public static function decide(Reservation $reservation, StepRequest $request, \DateTimeImmutable $now): StepDecision
    {
        return match (true) {
            self::isAlreadySo($reservation, $request) => StepDecision::Same,
            $request->revision !== $reservation->revision => StepDecision::Changed,
            default => self::byState($reservation, $request, $now),
        };
    }

    /**
     * The guest cancels, with the code of the reservation.
     */
    public static function guestCancels(Reservation $reservation, \DateTimeImmutable $now): StepDecision
    {
        return match ($reservation->state) {
            ReservationStates::CANCELLED, ReservationStates::DECLINED => StepDecision::Same,
            ReservationStates::REQUESTED, ReservationStates::EXPIRED, ReservationStates::CONFIRMED => $now < $reservation->startsAt ? StepDecision::Apply : StepDecision::NotPossible,
            default => StepDecision::NotPossible,
        };
    }

    /**
     * The steps that are possible now, for the buttons of the client.
     *
     * @param \DateTimeImmutable $now in the time zone of the restaurant
     *
     * @return list<string>
     */
    public static function possible(Reservation $reservation, \DateTimeImmutable $now): array
    {
        $steps = [];
        foreach (Step::cases() as $step) {
            $request = new StepRequest($step, $reservation->revision);
            // Without a target these are "already so" wherever they are possible at all.
            if (\in_array($step, [Step::Move, Step::Change], true) ? self::byState($reservation, $request, $now) === StepDecision::Apply : self::decide($reservation, $request, $now) === StepDecision::Apply) {
                $steps[] = $step->value;
            }
        }

        return $steps;
    }

    /**
     * Row 1.
     */
    private static function isAlreadySo(Reservation $reservation, StepRequest $request): bool
    {
        return match ($request->step) {
            Step::Confirm => $reservation->state === ReservationStates::CONFIRMED && self::isAt($reservation, $request->tableIds),
            Step::Decline => $reservation->state === ReservationStates::DECLINED,
            Step::Cancel => $reservation->state === ReservationStates::CANCELLED,
            Step::Seat => $reservation->state === ReservationStates::SEATED && self::isAt($reservation, $request->tableIds),
            Step::NoShow => $reservation->state === ReservationStates::NO_SHOW
                || ($reservation->state === ReservationStates::CONFIRMED
                    && $reservation->lastStep === Step::NoShow
                    && $request->revision === $reservation->revision - 1),
            Step::Free => $reservation->state === ReservationStates::SEATED && $reservation->freedAt !== null,
            Step::Restore => $reservation->state === ReservationStates::CONFIRMED
                && $reservation->lastStep === Step::Restore
                && $request->revision === $reservation->revision - 1
                && self::isAt($reservation, $request->tableIds),
            Step::Resume => $reservation->state === ReservationStates::SEATED && $reservation->freedAt === null && self::isAt($reservation, $request->tableIds),
            Step::Move, Step::Change => \in_array($reservation->state, ReservationStates::BLOCKING, true)
                && $reservation->freedAt === null
                && !self::isNewTime($reservation, $request)
                && !self::hasNewDetails($reservation, $request)
                && self::isAt($reservation, $request->tableIds),
        };
    }

    /**
     * Row 3.
     */
    private static function byState(Reservation $reservation, StepRequest $request, \DateTimeImmutable $now): StepDecision
    {
        $freed = $reservation->freedAt !== null;

        return match ([$request->step, $reservation->state]) {
            [Step::Confirm, ReservationStates::REQUESTED],
            [Step::Decline, ReservationStates::REQUESTED],
            [Step::Move, ReservationStates::REQUESTED],
            [Step::Change, ReservationStates::REQUESTED],
            [Step::Cancel, ReservationStates::CONFIRMED],
            [Step::Seat, ReservationStates::CONFIRMED],
            [Step::Move, ReservationStates::CONFIRMED],
            [Step::Change, ReservationStates::CONFIRMED] => StepDecision::Apply,
            [Step::Confirm, ReservationStates::EXPIRED],
            [Step::Decline, ReservationStates::EXPIRED] => $now < $reservation->startsAt ? StepDecision::Apply : StepDecision::NotPossible,
            [Step::Seat, ReservationStates::NO_SHOW] => $reservation->endsAt <= $now ? StepDecision::Over : StepDecision::Apply,
            [Step::NoShow, ReservationStates::CONFIRMED] => $now < $reservation->startsAt ? StepDecision::NotStarted : StepDecision::Apply,
            [Step::NoShow, ReservationStates::SEATED],
            [Step::Free, ReservationStates::SEATED] => $freed ? StepDecision::NotPossible : StepDecision::Apply,
            [Step::Move, ReservationStates::SEATED],
            [Step::Change, ReservationStates::SEATED] => $freed || self::isNewTime($reservation, $request) ? StepDecision::NotPossible : StepDecision::Apply,
            [Step::Restore, ReservationStates::CANCELLED] => $reservation->endsAt <= $now ? StepDecision::Over : StepDecision::Apply,
            [Step::Resume, ReservationStates::SEATED] => match (true) {
                !$freed => StepDecision::NotPossible,
                $reservation->endsAt <= $now && $now->format('Y-m-d') > $reservation->day => StepDecision::Over,
                default => StepDecision::Apply,
            },
            default => StepDecision::NotPossible,
        };
    }

    public static function isNewTime(Reservation $reservation, StepRequest $request): bool
    {
        return $request->startsAt !== null && $request->startsAt->getTimestamp() !== $reservation->startsAt->getTimestamp();
    }

    private static function hasNewDetails(Reservation $reservation, StepRequest $request): bool
    {
        $present = ['people' => $reservation->people, 'name' => $reservation->name, 'phone' => $reservation->phone, 'note' => $reservation->note];

        return array_any($request->details, static fn (int|string|null $value, string $field): bool => $value !== $present[$field]);
    }

    /**
     * @param list<string>|null $tableIds null = wherever it is
     */
    public static function isAt(Reservation $reservation, ?array $tableIds): bool
    {
        if ($tableIds === null) {
            return true;
        }
        $present = $reservation->tableIds();
        sort($present);
        sort($tableIds);

        return $present === $tableIds;
    }
}
