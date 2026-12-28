<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Dish;

use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartDataCollectorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Gives a part of a dish a new id when another line item of the cart has the same one.
 *
 * The ids of the parts come from the request. Shopware puts all line items of an order, nested
 * ones too, into one list by id (`LineItemTransformer`), so of two parts with one id only one was
 * stored. PHP turns an id like "7" into a number there, and the list renumbers those: they are
 * replaced as well.
 *
 * Runs in every calculation, and an order is always calculated before it is stored, so carts from
 * before the update are covered. Ids that are unique stay, and so do those of the dishes. The new
 * id is derived from the dish and the old id: a cart that is calculated without being stored gets
 * the same one every time.
 *
 * @psalm-api
 */
final readonly class DishPartIdCollector implements CartDataCollectorInterface
{
    #[\Override]
    public function collect(CartDataCollection $data, Cart $original, SalesChannelContext $context, CartBehavior $behavior): void
    {
        $lineItems = $original->getLineItems();
        $taken = [];
        foreach ($lineItems->getFlat() as $item) {
            $taken[$item->getId()] = true;
        }
        $used = [];
        foreach ($lineItems as $item) {
            $used[$item->getId()] = true;
        }

        foreach ($lineItems->filterType(ContainerLineItemFactory::TYPE) as $dish) {
            $parts = $dish->getChildren()->getElements();
            $changed = false;
            foreach ($parts as $part) {
                $id = $part->getId();
                if (isset($used[$id]) || (string) (int) $id === $id) {
                    do {
                        $id = Uuid::fromStringToHex($dish->getId() . '-' . $id);
                    } while (isset($taken[$id]));
                    $taken[$id] = true;
                    $part->setId($id);
                    $changed = true;
                }
                $used[$id] = true;
            }

            if ($changed) {
                // The collection has the ids as keys. The order counts: the product comes first.
                $dish->getChildren()->clear();
                foreach ($parts as $part) {
                    $dish->getChildren()->add($part);
                }
            }
        }
    }
}
