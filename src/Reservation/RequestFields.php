<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use ShopBite\Checkout\Cart\Dish\DishText;
use ShopBite\Time\IsoInstant;

/**
 * Reads the fields of a request, or refuses it naming the field and the rule, never the value.
 */
final readonly class RequestFields
{
    private const string ID = '/^[0-9a-f]{32}$/D';

    /**
     * @param array<array-key, mixed> $values
     * @param list<string>            $allowed
     */
    public function __construct(private array $values, array $allowed, private string $path = '')
    {
        foreach (array_keys($values) as $field) {
            if (!\in_array($field, $allowed, true)) {
                // The name of an unknown field comes from the client: not repeated.
                throw ReservationRefused::invalid($path . '*', 'has an unknown field. Allowed: ' . implode(', ', $allowed) . '.');
            }
        }
    }

    public function has(string $field): bool
    {
        return isset($this->values[$field]);
    }

    /**
     * Also when it is null, for a field that null removes.
     */
    public function names(string $field): bool
    {
        return \array_key_exists($field, $this->values);
    }

    public function int(string $field, int $min, int $max): int
    {
        $value = $this->values[$field] ?? null;
        if (!\is_int($value) || $value < $min || $value > $max) {
            throw $this->invalid($field, \sprintf('must be a whole number from %d to %d.', $min, $max));
        }

        return $value;
    }

    public function bool(string $field): bool
    {
        $value = $this->values[$field] ?? null;

        return \is_bool($value) ? $value : throw $this->invalid($field, 'must be a boolean.');
    }

    /**
     * Without control characters and outer spaces.
     */
    public function text(string $field, int $maxLength): string
    {
        return $this->optionalText($field, $maxLength) ?? throw $this->invalid($field, 'must not be empty.');
    }

    /**
     * A text() of which something is to be seen: Unicode counts the Hangul fillers as letters and the
     * empty Braille pattern as a symbol.
     */
    public function visibleText(string $field, int $maxLength): string
    {
        $value = $this->text($field, $maxLength);

        return preg_match('/[^\p{C}\p{Z}\p{M}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}\x{1D159}\x{13441}]/u', $value) === 1 ? $value : throw $this->invalid($field, 'must not be empty.');
    }

    public function optionalText(string $field, int $maxLength): ?string
    {
        $value = $this->values[$field] ?? '';
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw $this->invalid($field, 'must be a text.');
        }
        $value = DishText::clean((string) preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($value) > $maxLength) {
            throw $this->invalid($field, \sprintf('must have at most %d characters.', $maxLength));
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param non-empty-string $pattern
     */
    public function matching(string $field, string $pattern, string $rule): string
    {
        $value = $this->values[$field] ?? null;

        return \is_string($value) && preg_match($pattern, $value) === 1 ? $value : throw $this->invalid($field, $rule);
    }

    public function id(string $field): string
    {
        return $this->matching($field, self::ID, 'must be an id of 32 hexadecimal characters in lower case.');
    }

    /**
     * A day of the years 2000 to 2999, Y-m-d.
     */
    public function day(string $field): string
    {
        $rule = 'must be a day like 2027-01-02.';
        $day = $this->matching($field, '/^2\d{3}-\d{2}-\d{2}$/D', $rule);
        [$year, $month, $date] = array_map(\intval(...), explode('-', $day));

        return checkdate($month, $date, $year) ? $day : throw $this->invalid($field, $rule);
    }

    /**
     * A moment with an offset, to the minute.
     */
    public function moment(string $field): \DateTimeImmutable
    {
        $moment = IsoInstant::parse($this->values[$field] ?? null)
            ?? throw $this->invalid($field, 'must be an ISO 8601 date and time with an offset, e.g. 2027-01-02T19:00:00+01:00.');

        return $moment->setTimestamp(60 * intdiv($moment->getTimestamp(), 60));
    }

    /**
     * @return list<string>
     */
    public function ids(string $field, int $max): array
    {
        $ids = $this->list($field, 1, $max);
        foreach ($ids as $id) {
            if (!\is_string($id) || preg_match(self::ID, $id) !== 1) {
                throw $this->invalid($field, 'must be a list of ids of 32 hexadecimal characters in lower case.');
            }
        }

        /** @var list<string> $ids */
        return array_values(array_unique($ids));
    }

    /**
     * @return list<mixed>
     */
    public function list(string $field, int $min, int $max): array
    {
        $value = $this->values[$field] ?? null;
        if (!\is_array($value) || !array_is_list($value) || \count($value) < $min || \count($value) > $max) {
            throw $this->invalid($field, \sprintf('must be a list of %d to %d entries.', $min, $max));
        }

        return $value;
    }

    /**
     * A list of objects.
     *
     * @param list<string> $allowed
     *
     * @return list<self>
     */
    public function objects(string $field, int $min, int $max, array $allowed): array
    {
        $objects = [];
        foreach ($this->list($field, $min, $max) as $index => $value) {
            if (!\is_array($value)) {
                throw $this->invalid($field, 'must be a list of objects.');
            }
            $objects[] = new self($value, $allowed, \sprintf('%s%s[%d].', $this->path, $field, $index));
        }

        return $objects;
    }

    public function invalid(string $field, string $rule): ReservationRefused
    {
        return ReservationRefused::invalid($this->path . $field, $rule);
    }
}
