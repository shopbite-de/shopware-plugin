<?php

declare(strict_types=1);

namespace ShopBite\Product\SalesChannel;

use Shopware\Core\Framework\Struct\Struct;

/**
 * @psalm-api JSON shape of the product extension, read by the serializer
 */
final class MainVariantStruct extends Struct
{
    public function __construct(
        public readonly ?string $id,
    ) {
    }

    #[\Override]
    public function getApiAlias(): string
    {
        return 'shopbite_main_variant';
    }
}
