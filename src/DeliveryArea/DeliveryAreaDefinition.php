<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ListField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;

final class DeliveryAreaDefinition extends EntityDefinition
{
    public const string ENTITY_NAME = 'shopbite_delivery_area';

    #[\Override]
    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    #[\Override]
    public function getEntityClass(): string
    {
        return DeliveryAreaEntity::class;
    }

    #[\Override]
    public function getCollectionClass(): string
    {
        return DeliveryAreaCollection::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getDefaults(): array
    {
        return ['active' => true, 'position' => 0, 'minimumOrderValue' => 0.0, 'deliveryFee' => 0.0];
    }

    #[\Override]
    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            new IdField('id', 'id')->addFlags(new PrimaryKey(), new Required()),
            new StringField('name', 'name')->addFlags(new Required()),
            new BoolField('active', 'active'),
            new IntField('position', 'position'),
            new ListField('postal_codes', 'postalCodes', PostalCodeField::class)->addFlags(new Required()),
            new FloatField('minimum_order_value', 'minimumOrderValue'),
            new FloatField('delivery_fee', 'deliveryFee'),

            new FkField('sales_channel_id', 'salesChannelId', SalesChannelDefinition::class)->addFlags(new Required()),
            new ManyToOneAssociationField('salesChannel', 'sales_channel_id', SalesChannelDefinition::class, 'id', false),
        ]);
    }
}
