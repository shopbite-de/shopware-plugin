<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Promotion;

use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountLineItem;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackageCollection;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackager;
use Shopware\Core\Checkout\Promotion\Cart\PromotionCollector;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Lets a discount on the cart take the configured dishes that `DishPromotionProcessor` puts into
 * the cart. Shopware takes products only, so they are products while it selects.
 *
 * Only for discounts in percent and by an amount. A fixed price (for all items or per item) would
 * give every extra away, so it leaves configured dishes out, as before. Sets do as well: they are
 * found by Shopware's line item groups, which take products only.
 *
 * @psalm-api
 */
final class DishCartScopeDiscountPackager extends DiscountPackager
{
    private const array TYPES = [PromotionDiscountEntity::TYPE_PERCENTAGE, PromotionDiscountEntity::TYPE_ABSOLUTE];

    public function __construct(private readonly DiscountPackager $inner)
    {
    }

    #[\Override]
    public function getDecorated(): DiscountPackager
    {
        return $this->inner;
    }

    #[\Override]
    public function getMatchingItems(DiscountLineItem $discount, Cart $cart, SalesChannelContext $context): DiscountPackageCollection
    {
        $dishes = $cart->getLineItems()->filter(
            static fn (LineItem $lineItem): bool => $lineItem->getType() === ContainerLineItemFactory::TYPE && !$lineItem->hasChildren(),
        );
        if ($dishes->count() === 0
            || !\in_array($discount->getType(), self::TYPES, true)
            || $this->isFromOrderWithout($dishes->getKeys(), $discount, $cart)
        ) {
            return $this->inner->getMatchingItems($discount, $cart, $context);
        }

        foreach ($dishes as $dish) {
            $dish->setType(LineItem::PRODUCT_LINE_ITEM_TYPE);
        }
        try {
            return $this->inner->getMatchingItems($discount, $cart, $context);
        } finally {
            foreach ($dishes as $dish) {
                $dish->setType(ContainerLineItemFactory::TYPE);
            }
        }
    }

    /**
     * The Administration recalculates an edited order with its stored promotions. One stored
     * before configured dishes counted names none of them in its composition: the order keeps
     * the discount the guest was shown.
     *
     * @param array<array-key> $dishIds
     */
    private function isFromOrderWithout(array $dishIds, DiscountLineItem $discount, Cart $cart): bool
    {
        $behavior = $cart->getBehavior();
        if ($behavior === null
            || (!$behavior->hasPermission(PromotionCollector::PIN_MANUAL_PROMOTIONS) && !$behavior->hasPermission(PromotionCollector::PIN_AUTOMATIC_PROMOTIONS))
            || !$discount->hasPayloadValue('composition')
        ) {
            return false;
        }

        return array_intersect(array_column((array) $discount->getPayloadValue('composition'), 'id'), $dishIds) === [];
    }
}
