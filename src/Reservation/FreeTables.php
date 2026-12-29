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
 * Only a table that fits is suggested. A group that needs several tables gets them from the staff.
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
     */
    public static function among(array $tables, array $uses, array $ownIds, int $people, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now): self
    {
        $taken = $stillSeated = [];
        foreach ($uses as $use) {
            if ($use->takes($from, $to)) {
                $taken[] = $use->tableId;
            }
            if ($use->isOverstayed($from, $now)) {
                $stillSeated[$use->tableId] = $use->reservationId;
            }
        }

        return new self(array_values(array_filter(
            $tables,
            static fn (DiningTable $table): bool => ($table->active || \in_array($table->id, $ownIds, true)) && !\in_array($table->id, $taken, true),
        )), $people, $stillSeated);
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
