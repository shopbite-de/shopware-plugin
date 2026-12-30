<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * A stored reservation as the plugin's routes read it.
 *
 * Holds guest data (name, phone, note): never put it, or values of it, into a log or an exception.
 */
final readonly class Reservation
{
    public const string BY_GUEST = 'guest';
    public const string BY_STAFF = 'staff';

    /**
     * @param string             $day      the day whose service it belongs to, Y-m-d
     * @param list<DiningTable>  $tables
     * @param string             $state    as it is now: a request is read as expired once its hold time is over
     * @param bool               $isOnline a guest asked for it online
     * @param ?string            $cancelledBy one of the two BY_, only for what was asked for online
     */
    public function __construct(
        public string $id,
        public int $revision,
        public ?Step $lastStep,
        public string $state,
        public string $day,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public ?\DateTimeImmutable $freedAt,
        public int $people,
        /** Empty for guests without a reservation who gave none. */
        public string $name,
        public ?string $phone,
        public ?string $note,
        public array $tables,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $stateChangedAt,
        public ?string $stateChangedBy,
        public bool $isOnline = false,
        /** Set exactly while it is requested or expired: until when its tables are held. */
        public ?\DateTimeImmutable $holdUntil = null,
        public ?string $cancelledBy = null,
        /** Only while it is requested or expired: how many other ones that the staff can still answer have its number. */
        public ?int $sameNumber = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public function tableIds(): array
    {
        return array_map(static fn (DiningTable $table): string => $table->id, $this->tables);
    }

    /**
     * How many people the tables of the reservation have room for together.
     */
    public function seats(): int
    {
        return array_sum(array_map(static fn (DiningTable $table): int => $table->maxPeople, $this->tables));
    }

    /**
     * The shape of the README.
     *
     * @return array<string, mixed>
     */
    public function toArray(\DateTimeZone $timeZone, \DateTimeImmutable $now): array
    {
        $local = static fn (?\DateTimeImmutable $moment): ?string => $moment?->setTimezone($timeZone)->format(\DATE_ATOM);

        return [
            'id' => $this->id,
            'revision' => $this->revision,
            'state' => $this->state,
            'day' => $this->day,
            'startsAt' => $local($this->startsAt),
            'endsAt' => $local($this->endsAt),
            'freedAt' => $local($this->freedAt),
            'people' => $this->people,
            'name' => $this->name,
            'phone' => $this->phone,
            'note' => $this->note,
            'tables' => array_map(static fn (DiningTable $table): array => $table->toReference(), $this->tables),
            'createdAt' => $local($this->createdAt),
            'stateChangedAt' => $local($this->stateChangedAt),
            'stateChangedBy' => $this->stateChangedBy,
            'steps' => ReservationSteps::possible($this, $now->setTimezone($timeZone)),
            // Only here: without guests online every answer is as it was before.
            ...($this->isOnline ? ['request' => ['holdUntil' => $local($this->holdUntil), 'cancelledBy' => $this->cancelledBy, 'sameNumber' => $this->sameNumber]] : []),
        ];
    }
}
