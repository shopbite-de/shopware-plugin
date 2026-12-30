<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * The free tables for a visit and which of them is the best. First difference decides:
 *
 * 1. a table that fits (people between its smallest and largest number) before one that does not
 * 2. among those that fit: one where no guests have stayed past their planned end (TableUse)
 * 3. fewest empty seats
 * 4. the restaurant's own order of rooms and tables
 *
 * Only a table that fits is suggested. When no free table is large enough, several of one room are
 * suggested together. First difference decides:
 *
 * 1. where no guests have stayed past their planned end
 * 2. fewest tables
 * 3. fewest empty seats
 * 4. the restaurant's own order of rooms
 *
 * In a room the largest tables come first, and the last one is the smallest that is enough. The
 * smallest number of people of a table does not count then: the group is too large for each of them.
 * Whether they can be put together is up to the staff.
 */
final readonly class FreeTables
{
    /** @var list<DiningTable> the best one first */
    public array $tables;

    /**
     * @param list<DiningTable>     $free        in the order of the restaurant
     * @param array<string, string> $stillSeated table id => reservation whose guests stay longer
     */
    public function __construct(array $free, private int $people, private array $stillSeated = [])
    {
        // Sorting is stable, so the order of the restaurant decides between equals.
        usort($free, fn (DiningTable $a, DiningTable $b): int => $this->rank($a) <=> $this->rank($b));
        $this->tables = $free;
    }

    /**
     * Those of the restaurant's tables that a visit in [from, to) can take. A table is there for a
     * new visit when it is switched on; for a reservation that already has it, in any case.
     *
     * @param list<DiningTable>  $tables in the order of the restaurant
     * @param list<TableUse>     $uses   by the other reservations
     * @param list<string>       $ownIds the tables the reservation has
     * @param \DateTimeImmutable $from   not in the past
     * @param bool               $onlyEmpty not where guests stay past their planned end either
     */
    public static function among(array $tables, array $uses, array $ownIds, int $people, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now, bool $onlyEmpty = false): self
    {
        $taken = $stillSeated = [];
        foreach ($uses as $use) {
            $isOverstayed = $use->isOverstayed($from, $now);
            if ($use->takes($from, $to) || ($onlyEmpty && $isOverstayed)) {
                $taken[] = $use->tableId;
            }
            if ($isOverstayed) {
                $stillSeated[$use->tableId] = $use->reservationId;
            }
        }

        return new self(array_values(array_filter(
            $tables,
            static fn (DiningTable $table): bool => ($table->active || \in_array($table->id, $ownIds, true)) && !\in_array($table->id, $taken, true),
        )), $people, $stillSeated);
    }

    /**
     * @return list<string> the one best table, several together, or nothing
     */
    public function suggestedIds(): array
    {
        $best = $this->best();

        return $best === null ? $this->together() : [$best->id];
    }

    /**
     * The one free table that fits best, if there is one.
     */
    public function best(): ?DiningTable
    {
        $best = $this->tables[0] ?? null;

        return $best !== null && $best->fits($this->people) ? $best : null;
    }

    /**
     * Whether guests who have stayed past their planned end may still sit at one of these tables.
     *
     * @param list<string> $tableIds
     */
    public function isStillSeated(array $tableIds): bool
    {
        return array_any($tableIds, fn (string $id): bool => isset($this->stillSeated[$id]));
    }

    /**
     * @return list<string>
     */
    private function together(): array
    {
        if (array_any($this->tables, fn (DiningTable $table): bool => $table->maxPeople >= $this->people)) {
            return [];
        }
        $unmarked = array_values(array_filter($this->tables, fn (DiningTable $table): bool => !isset($this->stillSeated[$table->id])));

        return $this->bestGroup($unmarked) ?: $this->bestGroup($this->tables);
    }

    /**
     * @param list<DiningTable> $tables in the order of the restaurant
     *
     * @return list<string>
     */
    private function bestGroup(array $tables): array
    {
        $rooms = [];
        foreach ($tables as $table) {
            $rooms[$table->roomId][] = $table;
        }
        $best = [];
        $bestRank = null;
        foreach ($rooms as $room) {
            $group = $this->groupIn($room);
            $rank = [\count($group), array_sum(array_column($group, 'maxPeople'))];
            if ($group !== [] && ($bestRank === null || $rank < $bestRank)) {
                [$best, $bestRank] = [$group, $rank];
            }
        }

        return array_column($best, 'id');
    }

    /**
     * @param non-empty-list<DiningTable> $tables of one room, each too small for the group
     *
     * @return list<DiningTable> empty when they are not enough
     */
    private function groupIn(array $tables): array
    {
        usort($tables, static fn (DiningTable $a, DiningTable $b): int => $b->maxPeople <=> $a->maxPeople);
        $group = [];
        $rest = $this->people;
        while ($tables !== [] && \count($group) < Entry::MAX_TABLES) {
            $enough = array_filter($tables, static fn (DiningTable $table): bool => $table->maxPeople >= $rest);
            if ($enough !== []) {
                $smallest = min(array_column($enough, 'maxPeople'));

                return [...$group, ...\array_slice(array_filter($enough, static fn (DiningTable $table): bool => $table->maxPeople === $smallest), 0, 1)];
            }
            $largest = array_shift($tables);
            $group[] = $largest;
            $rest -= $largest->maxPeople;
        }

        return [];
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
                'stillSeated' => $this->stillSeated[$table->id] ?? null,
            ], $this->tables),
        ];
    }

    /**
     * @return array{bool, bool, int}
     */
    private function rank(DiningTable $table): array
    {
        $fits = $table->fits($this->people);

        // Those that do not fit stay in the order of the restaurant.
        return [!$fits, $fits && isset($this->stillSeated[$table->id]), $fits ? $table->maxPeople - $this->people : 0];
    }
}
