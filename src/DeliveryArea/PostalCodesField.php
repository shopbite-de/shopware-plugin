<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

use Shopware\Core\Framework\DataAbstractionLayer\Field\ListField;

/**
 * The postal codes of a delivery area: `[{"postalCode": "12345", "locality": null}]`. A list field
 * that can read whatever the column holds; DeliveryAreaWriteValidator checks the entries.
 *
 * @psalm-api
 */
final class PostalCodesField extends ListField
{
    #[\Override]
    protected function getSerializerClass(): string
    {
        return PostalCodesFieldSerializer::class;
    }
}
