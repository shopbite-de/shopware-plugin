<?php

declare(strict_types=1);

namespace ShopBite\Extension\Product;

use ShopBite\Product\SalesChannel\MainVariantProductDetailRoute;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\EntityExtension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ObjectField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/**
 * Declares the runtime field of the main variant: the Store API drops every extension of an
 * entity that is not an API aware field of its definition. Nothing is stored or loaded for it.
 *
 * @psalm-api
 */
final class ProductExtension extends EntityExtension
{
    #[\Override]
    public function extendFields(FieldCollection $collection): void
    {
        $collection->add(
            new ObjectField('shopbite_main_variant', MainVariantProductDetailRoute::EXTENSION)
                ->addFlags(new ApiAware(SalesChannelApiSource::class), new Runtime())
        );
    }

    #[\Override]
    public function getEntityName(): string
    {
        return ProductDefinition::ENTITY_NAME;
    }
}
