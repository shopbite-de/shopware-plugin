<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * One table of a requested, confirmed or seated reservation, and when it is taken.
 *
 * | reservation                     | takes the table                                            |
 * | ------------------------------- | ---------------------------------------------------------- |
 * | requested, its hold time runs   | from its start to its planned end                          |
 * | requested, the hold time is over | not at all: there is no TableUse for it (ReservationStore) |
 * | confirmed                       | from its start to its planned end                          |
 * | seated                          | from the moment the guests sat down to the planned end, so |
 * |                                 | also before its start                                      |
 * | seated, freed                   | until it was freed, at most to the planned end             |
 * | seated, past the planned end    | no longer (a forgotten "free" must not lose the table for  |
 * |                                 | the night), but the table is marked: isOverstayed()        |
 *
 * Both ends: a visit may begin in the moment another one ends.
 */
final readonly class TableUse
{
    /** How long after a planned end guests may still be there. Later "free" was forgotten. */
    public const int OVERSTAY_HOURS = 3;

    public function __construct(
        public string $tableId,
        public string $reservationId,
        private bool $isSeated,
        private \DateTimeImmutable $startsAt,
        private \DateTimeImmutable $endsAt,
        private ?\DateTimeImmutable $freedAt,
        /** A guest has asked for it, and nobody has answered yet. */
        public bool $isRequest = false,
    ) {
    }

    /**
     * Whether the table is taken at some moment of [from, to). $from is not in the past: when the
     * guests sat down does not matter then.
     */
    public function takes(\DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        $until = $this->freedAt === null ? $this->endsAt : min($this->freedAt, $this->endsAt);

        return ($this->isSeated || $this->startsAt < $to) && $until > $from;
    }

    /**
     * Whether the guests are past their planned end, not freed, and may still sit there when a
     * visit begins at $from.
     */
    public function isOverstayed(\DateTimeImmutable $from, \DateTimeImmutable $now): bool
    {
        return $this->isSeated
            && $this->freedAt === null
            && $this->endsAt <= $now
            && $from->getTimestamp() - $this->endsAt->getTimestamp() < 3600 * self::OVERSTAY_HOURS;
    }
}
