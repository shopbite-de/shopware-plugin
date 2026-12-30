<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * A new reservation as the staff sends it, or guests without one who sit down now. Holds guest data,
 * see Reservation.
 */
final readonly class Entry
{
    public const int MAX_NAME = 100;
    public const int MAX_PHONE = 40;
    public const int MAX_NOTE = 200;
    public const int MAX_TABLES = 20;

    /**
     * @param list<string>|null       $tableIds null = the best free table, or tables
     * @param \DateTimeImmutable|null $endsAt   null = by the settings
     */
    private function __construct(
        public string $attemptId,
        public int $people,
        public \DateTimeImmutable $startsAt,
        public string $name,
        public ?string $phone,
        public ?string $note,
        public ?array $tableIds,
        public ?\DateTimeImmutable $endsAt = null,
        public bool $isWalkIn = false,
    ) {
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public static function fromBody(array $body): self
    {
        $fields = new RequestFields($body, ['attemptId', 'people', 'startsAt', 'name', 'phone', 'note', 'tableIds']);

        return new self(
            self::attemptId($fields),
            $fields->int('people', 1, ReservationSettings::MAX_PEOPLE),
            $fields->moment('startsAt'),
            $fields->text('name', self::MAX_NAME),
            $fields->optionalText('phone', self::MAX_PHONE),
            $fields->optionalText('note', self::MAX_NOTE),
            $fields->has('tableIds') ? $fields->ids('tableIds', self::MAX_TABLES) : null,
        );
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public static function walkIn(array $body, \DateTimeImmutable $now): self
    {
        $fields = new RequestFields($body, ['attemptId', 'people', 'tableIds', 'name', 'until']);
        // To the minute, like every other start.
        $startsAt = $now->setTimestamp(60 * intdiv($now->getTimestamp(), 60));
        $until = $fields->has('until') ? $fields->moment('until') : null;
        if ($until !== null && $until->getTimestamp() - $startsAt->getTimestamp() > 60 * ReservationSettings::MAX_MINUTES) {
            throw $fields->invalid('until', \sprintf('must be at most %d minutes ahead.', ReservationSettings::MAX_MINUTES));
        }

        return new self(
            self::attemptId($fields),
            $fields->int('people', 1, ReservationSettings::MAX_PEOPLE),
            $startsAt,
            $fields->optionalText('name', self::MAX_NAME) ?? '',
            null,
            null,
            $fields->has('tableIds') ? $fields->ids('tableIds', self::MAX_TABLES) : null,
            $until,
            true,
        );
    }

    private static function attemptId(RequestFields $fields): string
    {
        return $fields->matching('attemptId', '/^[A-Za-z0-9_-]{8,64}$/D', 'must have 8 to 64 characters (A-Z a-z 0-9 _ -).');
    }
}
