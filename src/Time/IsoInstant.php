<?php

declare(strict_types=1);

namespace ShopBite\Time;

/**
 * Reads a point in time that a client sends or the configuration holds.
 */
final readonly class IsoInstant
{
    private const string PATTERN = '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d{1,6})?)?(Z|[+-]([01]\d|2[0-3]):[0-5]\d)$/D';

    /**
     * An ISO 8601 date and time with an offset; null for anything else, also for a day that does
     * not exist (PHP would roll 30 February over into March).
     */
    public static function parse(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value)
            || preg_match(self::PATTERN, $value, $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
            return null;
        }

        return new \DateTimeImmutable($value);
    }
}
