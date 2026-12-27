<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Promotion;

use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountLineItem;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackageCollection;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\SetGroupScopeFilter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Shopware checks the restriction of a discount twice: in the packager and here, on one unit of
 * each selected line item. `DishCartScopeDiscountPackager` shows configured dishes as products,
 * so they are products here too and "item is of type product" matches them both times.
 *
 * The units are copies that Shopware makes for this one discount, so nothing has to be undone.
 * Only a configured dish that the packager selected can be a container here.
 *
 * @psalm-api
 */
final class DishPackageRules extends SetGroupScopeFilter
{
    public function __construct(private readonly SetGroupScopeFilter $inner)
    {
    }

    #[\Override]
    public function getDecorated(): SetGroupScopeFilter
    {
        return $this->inner;
    }

    #[\Override]
    public function filter(DiscountLineItem $discount, DiscountPackageCollection $packages, SalesChannelContext $context): DiscountPackageCollection
    {
        foreach ($packages as $package) {
            foreach ($package->getCartItems() as $unit) {
                if ($unit->getType() === ContainerLineItemFactory::TYPE) {
                    $unit->setType(LineItem::PRODUCT_LINE_ITEM_TYPE);
                }
            }
        }

        return $this->inner->filter($discount, $packages, $context);
    }
}
