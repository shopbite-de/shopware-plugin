<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Ordering;

use ShopBite\Service\CustomFieldsInstaller;

/**
 * An order the window accepted for a later day, and what is written to it.
 *
 * The receipt is due in the morning, so the kitchen sees early what is ordered for the day. The
 * day is the one OrderingWindow counts the moment to, the day its service opened. "Kitchen time" is
 * the wished moment − lead time − PRINT_AHEAD_MINUTES, in real minutes:
 *
 * | # | order                                            | receipt is due                    |
 * | - | ------------------------------------------------ | --------------------------------- |
 * | 1 | for a later day                                  | PRINT_HOUR of that day            |
 * | 2 | after midnight, in the service of the day before | PRINT_HOUR of the day it opened   |
 * | 3 | kitchen time is before that (breakfast, night)   | kitchen time, also the day before |
 * | 4 | that has passed when the order is placed         | when the order is placed          |
 * | 5 | of today, also one placed after midnight         | nothing written, prints at once   |
 *
 * PRINT_HOUR is what the clock on the wall shows, also on the days it is changed. Row 4, because an
 * earlier time would look like a printer that does not answer.
 */
final readonly class Preorder
{
    /** The hour of the day, in the shop's time zone, at which the receipts of a later day print. */
    public const int PRINT_HOUR = 6;

    /** How long before the kitchen has to start the receipt prints at the latest. */
    public const int PRINT_AHEAD_MINUTES = 60;

    /** @var list<string> the fields only this plugin writes */
    public const array CUSTOM_FIELDS = [CustomFieldsInstaller::SHOPBITE_WISHED_AT, CustomFieldsInstaller::SHOPBITE_PRINT_AT];

    /**
     * @param \DateTimeImmutable $wishedAt in the shop's time zone
     */
    private function __construct(
        private \DateTimeImmutable $wishedAt,
        private \DateTimeImmutable $printAt,
    ) {
    }

    /**
     * Rows 1 to 4 of the table above.
     *
     * @param \DateTimeImmutable $wishedAt   in the shop's time zone
     * @param \DateTimeImmutable $serviceDay the day its service opened, in the shop's time zone
     */
    public static function of(\DateTimeImmutable $wishedAt, \DateTimeImmutable $serviceDay, int $leadTimeMinutes, \DateTimeImmutable $now): self
    {
        $kitchenTime = $wishedAt->getTimestamp() - 60 * ($leadTimeMinutes + self::PRINT_AHEAD_MINUTES);
        $printAt = min($serviceDay->setTime(self::PRINT_HOUR, 0)->getTimestamp(), $kitchenTime);

        return new self($wishedAt, $wishedAt->setTimestamp(max($printAt, $now->getTimestamp())));
    }

    /**
     * @return array<string, string>
     */
    public function customFields(): array
    {
        return [
            CustomFieldsInstaller::SHOPBITE_WISHED_AT => $this->wishedAt->format(\DATE_ATOM),
            CustomFieldsInstaller::SHOPBITE_PRINT_AT => $this->printAt->format(\DATE_ATOM),
        ];
    }

    /**
     * The calendar day of the wished moment in the shop, at 16:00 UTC like every date Shopware's
     * DeliveryDate writes, so it reads as the same day in and around Europe.
     */
    public function shippingDate(): string
    {
        return $this->wishedAt->format('Y-m-d') . ' 16:00:00.000';
    }
}
