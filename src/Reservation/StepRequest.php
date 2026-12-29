<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * A step the staff asks for, with the revision of the reservation it saw.
 */
final readonly class StepRequest
{
    /**
     * @param \DateTimeImmutable|null $startsAt new start, only for Step::Move
     * @param list<string>|null       $tableIds new tables, only for Step::Move and Step::Seat
     */
    public function __construct(
        public Step $step,
        public int $revision,
        public ?\DateTimeImmutable $startsAt = null,
        public ?array $tableIds = null,
    ) {
    }
}
