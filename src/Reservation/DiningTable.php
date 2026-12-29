<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * A table with its room. Active means that both are switched on.
 */
final readonly class DiningTable
{
    public function __construct(
        public string $id,
        public string $name,
        public string $roomId,
        public string $roomName,
        public int $minPeople,
        public int $maxPeople,
        public bool $active,
    ) {
    }

    public function fits(int $people): bool
    {
        return $this->minPeople <= $people && $people <= $this->maxPeople;
    }

    /**
     * @return array{id: string, name: string, roomId: string, roomName: string}
     */
    public function toReference(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'roomId' => $this->roomId, 'roomName' => $this->roomName];
    }
}
