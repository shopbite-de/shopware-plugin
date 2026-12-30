<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use function Psl\Type\int;
use function Psl\Type\string;

/**
 * The settings of one restaurant: one row of `shopbite_reservation_settings`, which is also the
 * lock of its book (ReservationStore::locked()). Without a row the feature is off.
 *
 * @psalm-type Durations = list<array{upToPeople: ?int, minutes: int}>
 */
final readonly class ReservationSettings
{
    public const string OFF = 'off';
    public const string BOOK = 'book';

    public const int MAX_PEOPLE = 500;
    public const int MIN_MINUTES = 15;
    public const int MAX_MINUTES = 720;

    /** What this version of the plugin can do beyond its first book, for clients that meet older ones. */
    private const array FEATURES = ['freeTimes', 'walkIn', 'restore', 'resume'];

    /** Hours without a deletion after which the client warns: the daily task missed a run. */
    private const int DELETION_OVERDUE_HOURS = 48;

    private const int DEFAULT_DELETE_AFTER_DAYS = 30;

    private const array DEFAULT_DURATIONS = [
        ['upToPeople' => 2, 'minutes' => 90],
        ['upToPeople' => 4, 'minutes' => 120],
        ['upToPeople' => 8, 'minutes' => 150],
        ['upToPeople' => null, 'minutes' => 180],
    ];

    /**
     * @param Durations $durations
     */
    public function __construct(
        public string $mode = self::OFF,
        public array $durations = self::DEFAULT_DURATIONS,
        public int $deleteAfterDays = self::DEFAULT_DELETE_AFTER_DAYS,
        public int $tablesRevision = 0,
        private ?\DateTimeImmutable $lastDeletionAt = null,
        private ?\DateTimeImmutable $createdAt = null,
    ) {
    }

    /**
     * @param array<string, mixed>|false $row
     */
    public static function fromRow(array|false $row): self
    {
        if ($row === false) {
            return new self();
        }
        /** @var Durations $durations */
        $durations = json_decode(string()->coerce($row['durations']), true, 8, \JSON_THROW_ON_ERROR);

        return new self(
            string()->coerce($row['mode']),
            $durations,
            int()->coerce($row['delete_after_days']),
            int()->coerce($row['tables_revision']),
            ReservationStore::moment($row['last_deletion_at']),
            ReservationStore::moment($row['created_at']),
        );
    }

    public function isOn(): bool
    {
        return $this->mode !== self::OFF;
    }

    public function minutesFor(int $people): int
    {
        foreach ($this->durations as $duration) {
            if ($duration['upToPeople'] === null || $people <= $duration['upToPeople']) {
                return $duration['minutes'];
            }
        }

        return self::MAX_MINUTES;
    }

    /**
     * What ended before this moment is past its deletion period: deleted by the task, and left out
     * by every read until then.
     */
    public function keptSince(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->setTimestamp($now->getTimestamp() - 86400 * $this->deleteAfterDays);
    }

    /**
     * With the changes of a PATCH.
     *
     * @param array<array-key, mixed> $body
     */
    public function with(array $body): self
    {
        $fields = new RequestFields($body, ['reservations', 'durations', 'deleteAfterDays']);
        if ($body === []) {
            throw $fields->invalid('*', 'has nothing to change.');
        }

        return new self(
            \array_key_exists('reservations', $body)
                ? $fields->matching('reservations', '/^(' . self::OFF . '|' . self::BOOK . ')$/D', 'must be "off" or "book".')
                : $this->mode,
            \array_key_exists('durations', $body) ? self::durationsFrom($fields) : $this->durations,
            \array_key_exists('deleteAfterDays', $body) ? $fields->int('deleteAfterDays', 1, 365) : $this->deleteAfterDays,
            $this->tablesRevision,
            $this->lastDeletionAt,
            $this->createdAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(\DateTimeZone $timeZone, \DateTimeImmutable $now): array
    {
        $since = $this->lastDeletionAt ?? $this->createdAt;

        return [
            'reservations' => $this->mode,
            // Not while it is off: then every answer is as it was before.
            ...($this->isOn() ? ['features' => self::FEATURES] : []),
            'durations' => $this->durations,
            'deleteAfterDays' => $this->deleteAfterDays,
            'deletion' => [
                'lastRunAt' => $this->lastDeletionAt?->setTimezone($timeZone)->format(\DATE_ATOM),
                'overdue' => $since !== null && $now->getTimestamp() - $since->getTimestamp() > 3600 * self::DELETION_OVERDUE_HOURS,
            ],
        ];
    }

    /**
     * @return Durations
     */
    private static function durationsFrom(RequestFields $fields): array
    {
        $durations = [];
        $previous = 0;
        $steps = $fields->objects('durations', 1, 10, ['upToPeople', 'minutes']);
        foreach ($steps as $index => $step) {
            $isLast = $index === \count($steps) - 1;
            if ($isLast && $step->has('upToPeople')) {
                throw $step->invalid('upToPeople', 'must be null in the last entry.');
            }
            $upToPeople = $isLast ? null : $step->int('upToPeople', $previous + 1, self::MAX_PEOPLE);
            $previous = $upToPeople ?? $previous;
            $durations[] = ['upToPeople' => $upToPeople, 'minutes' => $step->int('minutes', self::MIN_MINUTES, self::MAX_MINUTES)];
        }

        return $durations;
    }
}
