<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

/**
 * Finds the delivery area of an address. Postal codes are compared without blanks and case,
 * localities without case, accents and punctuation ("Müsterdorf" = "MUESTERDORF" = "Musterdorf").
 * Abbreviations ("St." for "Sankt") are not resolved: add the other spelling as a second entry.
 *
 * Overlapping areas: an entry that names the locality of the address wins over an entry for the
 * whole postal code; among equals the first area of the collection wins, which
 * DeliveryAreas::active() sorts as the Administration lists them (position, name, id).
 */
final readonly class DeliveryAreaMatcher
{
    public static function match(DeliveryAreaCollection $areas, string $postalCode, string $locality): ?DeliveryAreaEntity
    {
        $locality = self::normalizeLocality($locality);
        $wholePostalCode = null;
        foreach (self::entries($areas, $postalCode) as [$area, $served]) {
            if ($served === '') {
                $wholePostalCode ??= $area;
            } elseif ($served === $locality) {
                return $area;
            }
        }

        return $wholePostalCode;
    }

    /**
     * Whether an area names a locality for this postal code, so that the postal code alone does
     * not decide the area.
     */
    public static function dependsOnLocality(DeliveryAreaCollection $areas, string $postalCode): bool
    {
        foreach (self::entries($areas, $postalCode) as [, $served]) {
            if ($served !== '') {
                return true;
            }
        }

        return false;
    }

    public static function normalizeLocality(string $locality): string
    {
        // Decomposed, an accent is a character of its own (\p{Mn}) and can be dropped.
        $locality = (string) \Normalizer::normalize(mb_strtolower($locality), \Normalizer::FORM_D);
        $locality = (string) preg_replace('/\p{Mn}+/u', '', $locality);
        // The umlauts are plain vowels now, so their spelled out form has to become one as well.
        $locality = strtr($locality, ['ß' => 'ss', 'ae' => 'a', 'oe' => 'o', 'ue' => 'u']);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $locality));
    }

    /**
     * A locality without letters and digits ("-"). It is neither a place nor empty (= the whole
     * postal code), so it is refused on write and matches nothing.
     */
    public static function isUnusableLocality(string $locality): bool
    {
        return self::normalizeLocality($locality) === '' && self::withoutBlanks($locality) !== '';
    }

    public static function isUnusablePostalCode(string $postalCode): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', $postalCode) !== 1;
    }

    /**
     * An object with a string postalCode, a string or null locality and nothing else.
     *
     * @psalm-assert-if-true array{postalCode: string, locality?: string|null} $entry
     */
    public static function isEntry(mixed $entry): bool
    {
        return \is_array($entry)
            && \is_string($entry['postalCode'] ?? null)
            && \is_string($entry['locality'] ?? '')
            && array_diff_key($entry, ['postalCode' => 1, 'locality' => 1]) === [];
    }

    /**
     * @psalm-assert-if-true array{postalCode: string, locality?: string|null} $entry
     */
    public static function isUsableEntry(mixed $entry): bool
    {
        return self::isEntry($entry) && !self::isUnusablePostalCode($entry['postalCode']) && !self::isUnusableLocality($entry['locality'] ?? '');
    }

    /**
     * Whether an address can match the area at all.
     */
    public static function isUsable(DeliveryAreaEntity $area): bool
    {
        return $area->getPostalCodes() !== [];
    }

    private static function normalizePostalCode(string $postalCode): string
    {
        return mb_strtoupper(self::withoutBlanks($postalCode));
    }

    private static function withoutBlanks(string $text): string
    {
        return (string) preg_replace('/[\s\p{Z}]+/u', '', $text);
    }

    /**
     * The entries for a postal code: area and normalized locality ('' = the whole postal code).
     *
     * @return iterable<array{DeliveryAreaEntity, string}>
     */
    private static function entries(DeliveryAreaCollection $areas, string $postalCode): iterable
    {
        $postalCode = self::normalizePostalCode($postalCode);
        foreach ($areas as $area) {
            foreach ($area->getPostalCodes() as $entry) {
                if (self::normalizePostalCode($entry['postalCode']) === $postalCode) {
                    yield [$area, self::normalizeLocality($entry['locality'] ?? '')];
                }
            }
        }
    }
}
