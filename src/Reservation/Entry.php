<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * A new reservation as the staff or a guest sends it, or guests without one who sit down now. Holds guest data,
 * see Reservation.
 */
final readonly class Entry
{
    public const int MAX_NAME = 100;
    public const int MAX_PHONE = 40;
    public const int MAX_NOTE = 200;
    public const int MAX_TABLES = 20;

    /** Of a guest online. The shortest numbers with their area code have about as many. */
    private const int MIN_PHONE_DIGITS = 7;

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
        /** null = any; guests take the best table there (GuestTables) */
        public ?string $roomId = null,
    ) {
    }

    /**
     * What a guest asks for online. The guest names a room at most, never a table.
     *
     * The attempt is stored as a hash that no entry of the staff has: whoever sends an attempt again
     * gets the code of that reservation, so it must neither meet one of the staff nor be readable in
     * the database. For the same reason it has to be longer than theirs, and random.
     *
     * @param array<array-key, mixed> $body
     */
    public static function byGuest(array $body): self
    {
        $fields = new RequestFields($body, ['attemptId', 'people', 'startsAt', 'roomId', 'name', 'phone', 'note']);
        $attemptId = $fields->matching('attemptId', '/^[A-Za-z0-9_-]{20,64}$/D', 'must have 20 to 64 random characters (A-Z a-z 0-9 _ -).');
        $phone = $fields->text('phone', self::MAX_PHONE);
        if (preg_match('/^\+?[0-9 ()\/.-]+$/D', $phone) !== 1 || \strlen(self::digits($phone)) < self::MIN_PHONE_DIGITS) {
            throw $fields->invalid('phone', \sprintf('must be a telephone number with at least %d digits.', self::MIN_PHONE_DIGITS));
        }

        return new self(
            hash('sha256', 'guest ' . $attemptId),
            $fields->int('people', 1, ReservationSettings::MAX_PEOPLE),
            $fields->moment('startsAt'),
            $fields->visibleText('name', self::MAX_NAME),
            $phone,
            $fields->optionalText('note', self::MAX_NOTE),
            null,
            roomId: $fields->has('roomId') ? $fields->id('roomId') : null,
        );
    }

    /**
     * One writing for a telephone number, to compare it: digits with the country code. A number that
     * starts with one zero is a German one.
     */
    public static function normalPhone(string $phone): string
    {
        $isInternational = preg_match('/^\s*(\+|00)/', $phone) === 1;
        $digits = self::digits($isInternational ? str_replace('(0)', '', $phone) : $phone);

        $normal = match (true) {
            str_starts_with($digits, '00') => substr($digits, 2),
            !$isInternational && str_starts_with($digits, '0') => '49' . substr($digits, 1),
            default => $digits,
        };

        // +49 030: the zero belongs to calls within Germany. Other countries keep theirs, like Italy.
        return (string) preg_replace('/^490/', '49', $normal);
    }

    private static function digits(string $phone): string
    {
        return (string) preg_replace('/\D/', '', $phone);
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
