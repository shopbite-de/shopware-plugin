<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea\SalesChannel;

use Shopware\Core\Framework\Struct\Struct;

/**
 * @psalm-api JSON shape of the Store API response, read by the serializer
 */
final class DeliveryAreaStruct extends Struct
{
    public function __construct(
        /** Whether delivery areas are in effect (switched on and at least one active area) */
        public readonly bool $enabled,
        public readonly bool $served,
        /** No locality was sent, but the postal code is only served in part or belongs to several areas */
        public readonly bool $localityRequired,
        /** @var array{id: string, name: string, postalCodes: list<array{postalCode: string, locality: string|null}>, minimumOrderValue: float, deliveryFee: float}|null */
        public readonly ?array $area,
    ) {
    }

    #[\Override]
    public function getApiAlias(): string
    {
        return 'shopbite_delivery_area_check';
    }
}
