<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * The free tables for a visit and which of them is the best. First difference decides:
 *
 * 1. a table that fits (people between its smallest and largest number) before one that does not
 * 2. among those that fit: fewest empty seats
 * 3. the restaurant's own order of rooms and tables
 *
 * Only a table that fits is suggested. A group that needs several tables gets them from the staff.
 */
final readonly class FreeTables
{
    /** @var list<DiningTable> the best one first */
    public array $tables;

    /**
     * @param list<DiningTable> $free in the order of the restaurant
     */
    public function __construct(array $free, private int $people)
    {
        // Sorting is stable, so the order of the restaurant decides between equals.
        usort($free, fn (DiningTable $a, DiningTable $b): int => $this->rank($a) <=> $this->rank($b));
        $this->tables = $free;
    }

    /**
     * @return list<string> the one best table, or nothing
     */
    public function suggestedIds(): array
    {
        $best = $this->tables[0] ?? null;

        return $best !== null && $best->fits($this->people) ? [$best->id] : [];
    }

    /**
     * Those of the given tables that are not free.
     *
     * @param list<string> $tableIds
     *
     * @return list<string>
     */
    public function missing(array $tableIds): array
    {
        return array_values(array_diff($tableIds, array_map(static fn (DiningTable $table): string => $table->id, $this->tables)));
    }

    /**
     * @return array{suggestedTableIds: list<string>, freeTables: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'suggestedTableIds' => $this->suggestedIds(),
            'freeTables' => array_map(fn (DiningTable $table): array => [
                ...$table->toReference(),
                'minPeople' => $table->minPeople,
                'maxPeople' => $table->maxPeople,
                'fits' => $table->fits($this->people),
            ], $this->tables),
        ];
    }

    private function rank(DiningTable $table): int
    {
        return $table->fits($this->people) ? $table->maxPeople - $this->people : \PHP_INT_MAX;
    }
}
