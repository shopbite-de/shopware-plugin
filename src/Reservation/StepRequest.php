<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * A step the staff asks for, with the revision of the reservation it saw. Can hold guest data, see
 * Reservation.
 */
final readonly class StepRequest
{
    /**
     * @param \DateTimeImmutable|null $startsAt new start, only for Step::Move and Step::Change
     * @param list<string>|null       $tableIds new tables, only for these, Step::Confirm, Step::Seat, Step::Restore and Step::Resume
     * @param array{people?: int, name?: string, phone?: ?string, note?: ?string} $details only for Step::Change; what is missing stays
     */
    public function __construct(
        public Step $step,
        public int $revision,
        public ?\DateTimeImmutable $startsAt = null,
        public ?array $tableIds = null,
        public array $details = [],
    ) {
    }
}
