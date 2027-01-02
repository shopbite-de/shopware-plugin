<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use function Psl\Type\bool;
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
    /** The book, and guests ask for tables online. */
    public const string ONLINE = 'online';

    public const int MAX_PEOPLE = 500;
    public const int MIN_MINUTES = 15;
    public const int MAX_MINUTES = 720;

    /** What this version of the plugin can do beyond its first book, for clients that meet older ones. */
    private const array FEATURES = ['freeTimes', 'walkIn', 'restore', 'resume', 'requests', 'push', 'pushCancelled'];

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
     * What guests can ask for online: field => column, default, smallest and largest value. The
     * minimum notice leaves the staff at least half an hour to answer (GuestTimes::holdUntil()).
     *
     * @var array<string, array{string, int, int, int}>
     */
    private const array ONLINE_FIELDS = [
        'minimumNoticeMinutes' => ['minimum_notice_minutes', 120, 60, 10080],
        'daysAhead' => ['days_ahead', 60, 1, VisitTime::MAX_DAYS_AHEAD - 1],
        'lastArrivalMinutes' => ['last_arrival_minutes', 60, 0, self::MAX_MINUTES],
        'largestOnlineGroup' => ['largest_online_group', 9, 1, self::MAX_PEOPLE],
        'holdMinutes' => ['hold_minutes', 120, 15, 1440],
    ];

    /**
     * @param Durations          $durations
     * @param array<string, int> $online    by the names of ONLINE_FIELDS; the default for what is missing
     */
    public function __construct(
        public string $mode = self::OFF,
        public array $durations = self::DEFAULT_DURATIONS,
        public int $deleteAfterDays = self::DEFAULT_DELETE_AFTER_DAYS,
        public int $tablesRevision = 0,
        private ?\DateTimeImmutable $lastDeletionAt = null,
        private ?\DateTimeImmutable $createdAt = null,
        private array $online = [],
        private bool $push = false,
    ) {
    }

    /** How long before a visit guests can ask for it at the latest. */
    public function minimumNoticeMinutes(): int
    {
        return $this->online('minimumNoticeMinutes');
    }

    /** For how many days after today. */
    public function daysAhead(): int
    {
        return $this->online('daysAhead');
    }

    /** How long before closing guests can arrive at the latest. */
    public function lastArrivalMinutes(): int
    {
        return $this->online('lastArrivalMinutes');
    }

    public function largestOnlineGroup(): int
    {
        return $this->online('largestOnlineGroup');
    }

    /** How many minutes of opening time a request holds its table. */
    public function holdMinutes(): int
    {
        return $this->online('holdMinutes');
    }

    /**
     * @return array<string, int> column => value
     */
    public function onlineColumns(): array
    {
        $columns = [];
        foreach (self::ONLINE_FIELDS as $field => [$column]) {
            $columns[$column] = $this->online($field);
        }

        return $columns;
    }

    /**
     * @param key-of<self::ONLINE_FIELDS> $field
     */
    private function online(string $field): int
    {
        return $this->online[$field] ?? self::ONLINE_FIELDS[$field][1];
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
            // Not there yet while an update has brought the code and not run its migration.
            array_map(static fn (array $field): int => int()->coerce($row[$field[0]] ?? $field[1]), self::ONLINE_FIELDS),
            bool()->coerce($row['guest_push'] ?? false),
        );
    }

    public function isOnline(): bool
    {
        return $this->mode === self::ONLINE;
    }

    public function isOn(): bool
    {
        return $this->mode !== self::OFF;
    }

    /**
     * Whether guests can have messages about their table on their device. Also in `book`, for those who
     * asked before.
     */
    public function sendsPush(): bool
    {
        return $this->isOn() && $this->push;
    }

    /**
     * As it is set, whether the reservations are on or off.
     */
    public function isPushSet(): bool
    {
        return $this->push;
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
        $fields = new RequestFields($body, ['reservations', 'durations', 'deleteAfterDays', 'push', ...array_keys(self::ONLINE_FIELDS)]);
        if ($body === []) {
            throw $fields->invalid('*', 'has nothing to change.');
        }

        $online = $this->online;
        foreach (self::ONLINE_FIELDS as $field => [, , $min, $max]) {
            if (\array_key_exists($field, $body)) {
                $online[$field] = $fields->int($field, $min, $max);
            }
        }

        return new self(
            \array_key_exists('reservations', $body)
                ? $fields->matching('reservations', '/^(' . self::OFF . '|' . self::BOOK . '|' . self::ONLINE . ')$/D', 'must be "off", "book" or "online".')
                : $this->mode,
            \array_key_exists('durations', $body) ? self::durationsFrom($fields) : $this->durations,
            \array_key_exists('deleteAfterDays', $body) ? $fields->int('deleteAfterDays', 1, 365) : $this->deleteAfterDays,
            $this->tablesRevision,
            $this->lastDeletionAt,
            $this->createdAt,
            $online,
            \array_key_exists('push', $body) ? $fields->bool('push') : $this->push,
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
            ...($this->isOn() ? array_combine(array_keys(self::ONLINE_FIELDS), array_values($this->onlineColumns())) : []),
            ...($this->isOn() ? ['push' => $this->push] : []),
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
