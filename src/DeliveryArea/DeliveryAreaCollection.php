<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * @extends EntityCollection<DeliveryAreaEntity>
 */
final class DeliveryAreaCollection extends EntityCollection
{
    #[\Override]
    protected function getExpectedClass(): string
    {
        return DeliveryAreaEntity::class;
    }
}
