<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

/**
 * Where a delivery goes, and the area it is in (null = outside every area).
 */
final readonly class DeliveryDestination
{
    public function __construct(
        public string $postalCode,
        public string $locality,
        public ?DeliveryAreaEntity $area,
    ) {
    }
}
