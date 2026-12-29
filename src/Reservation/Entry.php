<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * A new reservation as the staff sends it. Holds guest data, see Reservation.
 */
final readonly class Entry
{
    public const int MAX_NAME = 100;
    public const int MAX_PHONE = 40;
    public const int MAX_NOTE = 200;
    public const int MAX_TABLES = 20;

    /**
     * @param list<string>|null $tableIds null = the best free table
     */
    private function __construct(
        public string $attemptId,
        public int $people,
        public \DateTimeImmutable $startsAt,
        public string $name,
        public ?string $phone,
        public ?string $note,
        public ?array $tableIds,
    ) {
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public static function fromBody(array $body): self
    {
        $fields = new RequestFields($body, ['attemptId', 'people', 'startsAt', 'name', 'phone', 'note', 'tableIds']);

        return new self(
            $fields->matching('attemptId', '/^[A-Za-z0-9_-]{8,64}$/D', 'must have 8 to 64 characters (A-Z a-z 0-9 _ -).'),
            $fields->int('people', 1, ReservationSettings::MAX_PEOPLE),
            $fields->moment('startsAt'),
            $fields->text('name', self::MAX_NAME),
            $fields->optionalText('phone', self::MAX_PHONE),
            $fields->optionalText('note', self::MAX_NOTE),
            $fields->has('tableIds') ? $fields->ids('tableIds', self::MAX_TABLES) : null,
        );
    }
}
