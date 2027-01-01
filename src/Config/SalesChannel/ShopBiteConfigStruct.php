<?php

declare(strict_types=1);

namespace ShopBite\Config\SalesChannel;

use Shopware\Core\Framework\Struct\Struct;

/** @psalm-api  */
final class ShopBiteConfigStruct extends Struct
{
    public function __construct(
        public readonly bool $isCheckoutEnabled,
        public readonly ?string $addressStreet = null,
        public readonly ?string $addressPostalCode = null,
        public readonly ?string $addressCity = null,
        public readonly ?string $telephone = null,
        public readonly ?string $googleBusinessProfileUrl = null,
        public readonly ?string $menuCategoryId = null,
        /**
         * The active shipping methods of the sales channel, see ShippingMethodFulfillment.
         *
         * @var list<array{id: string, fulfillment: string, leadTimeMinutes: int}>
         */
        public readonly array $shippingMethods = [],
        /** For how many days after today the shop takes orders, 0 = only for today. */
        public readonly int $preorderDays = 0,
        /**
         * Only in the answer while guests can ask for a table online.
         *
         * @var array{largestGroup: int, daysAhead: int}|null
         */
        public readonly ?array $reservations = null,
        /**
         * Only in the answer while guests can have messages about their table.
         *
         * @var array{publicKey: string}|null
         */
        public readonly ?array $reservationPush = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $values = parent::jsonSerialize();
        if ($this->reservations === null) {
            unset($values['reservations']);
        }
        if ($this->reservationPush === null) {
            unset($values['reservationPush']);
        }

        return $values;
    }
}
