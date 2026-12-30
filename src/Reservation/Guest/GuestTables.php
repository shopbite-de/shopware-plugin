<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest;

use ShopBite\Reservation\DiningTable;
use ShopBite\Reservation\FreeTables;
use ShopBite\Reservation\TableUse;

/**
 * The table a guest gets who asks online: the best single one by FreeTables that is switched on and
 * fits. Several tables together stay up to the staff.
 *
 * Requests that nobody has answered yet never hold more than half of the tables at one time. So
 * whoever sends requests in masses, from however many addresses, cannot close the restaurant for a
 * whole evening: the other half is left for the staff and the guests who call.
 */
final readonly class GuestTables
{
    /** @var list<DiningTable> in the order of the restaurant */
    private array $tables;

    /**
     * @param list<DiningTable> $tables
     */
    public function __construct(array $tables)
    {
        $this->tables = array_values(array_filter($tables, static fn (DiningTable $table): bool => $table->active));
    }

    /**
     * The largest group one table is made for, 0 without a table.
     */
    public function largestGroup(): int
    {
        return max([0, ...array_map(static fn (DiningTable $table): int => $table->maxPeople, $this->tables)]);
    }

    /**
     * @param list<TableUse> $uses   of the time around
     * @param ?string        $roomId null = any
     */
    public function best(array $uses, int $people, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now, ?string $roomId = null): ?DiningTable
    {
        $held = [];
        foreach ($uses as $use) {
            if ($use->isRequest && $use->takes($from, $to)) {
                $held[$use->tableId] = true;
            }
        }
        if (2 * \count($held) >= \count($this->tables)) {
            return null;
        }
        $tables = $roomId === null ? $this->tables : array_values(array_filter($this->tables, static fn (DiningTable $table): bool => $table->roomId === $roomId));

        return FreeTables::among($tables, $uses, [], $people, $from, $to, $now)->best();
    }
}
