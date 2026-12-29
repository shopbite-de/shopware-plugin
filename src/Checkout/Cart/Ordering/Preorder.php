<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Ordering;

use ShopBite\Service\CustomFieldsInstaller;

/**
 * An order the window accepted for a later day, and what is written to it.
 */
final readonly class Preorder
{
    /** How long before the kitchen has to start the receipt prints. */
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
     * The receipt is due the lead time and PRINT_AHEAD_MINUTES before the wished moment, in real
     * minutes; at once when that has already passed (an earlier time would look like a printer
     * that does not answer).
     */
    public static function of(\DateTimeImmutable $wishedAt, int $leadTimeMinutes, \DateTimeImmutable $now): self
    {
        $printAt = $wishedAt->getTimestamp() - 60 * ($leadTimeMinutes + self::PRINT_AHEAD_MINUTES);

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
