<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * Rooms and tables as the management sends them, in the order of the restaurant.
 *
 * @psalm-type Table = array{id: string, name: string, minPeople: int, maxPeople: int, active: bool}
 * @psalm-type Room = array{id: string, name: string, active: bool, tables: list<Table>}
 */
final readonly class RoomPlan
{
    private const int MAX_ROOMS = 30;
    private const int MAX_TABLES = 300;
    private const int MAX_NAME = 64;

    /**
     * @param list<Room> $rooms
     */
    public function __construct(public array $rooms, public int $revision)
    {
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public static function fromBody(array $body): self
    {
        $fields = new RequestFields($body, ['revision', 'rooms']);
        $revision = $fields->int('revision', 0, \PHP_INT_MAX);
        $ids = [];
        $rooms = [];
        $count = 0;
        foreach ($fields->objects('rooms', 0, self::MAX_ROOMS, ['id', 'name', 'active', 'tables']) as $room) {
            $tables = [];
            foreach ($room->objects('tables', 0, self::MAX_TABLES, ['id', 'name', 'minPeople', 'maxPeople', 'active']) as $table) {
                $minPeople = $table->int('minPeople', 1, ReservationSettings::MAX_PEOPLE);
                $tables[] = [
                    'id' => $ids[] = $table->id('id'),
                    'name' => $table->text('name', self::MAX_NAME),
                    'minPeople' => $minPeople,
                    'maxPeople' => $table->int('maxPeople', $minPeople, ReservationSettings::MAX_PEOPLE),
                    'active' => $table->bool('active'),
                ];
            }
            $count += \count($tables);
            $rooms[] = [
                'id' => $ids[] = $room->id('id'),
                'name' => $room->text('name', self::MAX_NAME),
                'active' => $room->bool('active'),
                'tables' => $tables,
            ];
        }
        if ($count > self::MAX_TABLES) {
            throw $fields->invalid('rooms', \sprintf('must have at most %d tables.', self::MAX_TABLES));
        }
        if (\count(array_unique($ids)) !== \count($ids)) {
            throw $fields->invalid('rooms', 'must not use an id twice.');
        }

        return new self($rooms, $revision);
    }

    /**
     * @return list<string>
     */
    public function roomIds(): array
    {
        return array_column($this->rooms, 'id');
    }

    /**
     * @return list<string>
     */
    public function tableIds(): array
    {
        return array_column(array_merge(...array_column($this->rooms, 'tables')), 'id');
    }
}
