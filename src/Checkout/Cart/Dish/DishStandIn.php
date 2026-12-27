<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Dish;

use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;

/**
 * A configured dish as one line item: its product (id, category, tags, properties, ...: what
 * conditions look at) under the id, with the quantity and with the full price of the dish.
 */
final class DishStandIn
{
    /**
     * @return LineItem|null a new line item without children, null when the dish does not have its product
     */
    public static function of(LineItem $dish): ?LineItem
    {
        $productId = $dish->getReferencedId();
        foreach ($dish->getChildren() as $child) {
            if ($productId === null || $child->getType() !== LineItem::PRODUCT_LINE_ITEM_TYPE || $child->getReferencedId() !== $productId) {
                continue;
            }

            $standIn = clone $child;
            $standIn->setId($dish->getId());
            $standIn->setGood($dish->isGood());
            $standIn->setStackable(true);
            if ($standIn->getQuantity() !== $dish->getQuantity()) {
                $standIn->setQuantity($dish->getQuantity());
            }
            $standIn->setStackable($dish->isStackable());
            $price = $dish->getPrice();
            $standIn->setPrice($price === null ? null : new CalculatedPrice(
                $price->getUnitPrice(),
                $price->getTotalPrice(),
                $price->getCalculatedTaxes(),
                $price->getTaxRules(),
                $dish->getQuantity(),
                $child->getPrice()?->getReferencePrice(),
                $child->getPrice()?->getListPrice(),
                $child->getPrice()?->getRegulationPrice(),
            ));

            return $standIn;
        }

        return null;
    }
}
