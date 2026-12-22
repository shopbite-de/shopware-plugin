<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;

/**
 * One entry of a delivery area's postal code list: `{"postalCode": "12345", "locality": null}`.
 * The ListField of DeliveryAreaDefinition creates it by class name to validate every entry, so a
 * malformed list is refused by the Admin API with the path of the wrong value.
 *
 * @psalm-api
 */
final class PostalCodeField extends JsonField
{
    public function __construct(string $storageName, string $propertyName)
    {
        parent::__construct($storageName, $propertyName, [
            new StringField('postalCode', 'postalCode')->addFlags(new Required()),
            new StringField('locality', 'locality'),
        ]);
    }
}
