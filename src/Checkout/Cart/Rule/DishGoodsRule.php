<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Rule;

use ShopBite\Checkout\Cart\Dish\DishStandIn;
use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Rule\CartRuleScope;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Rule\RuleScope;

/**
 * Shows a condition that adds goods up every configured dish as one item: its product, with the
 * quantity and the full price of the dish. Shopware goes through all levels of the cart, and the
 * price of a container is the sum of its children, so it counts them twice.
 *
 * So a configured dish is one item for "Number of distinct products" and as many as its quantity
 * for "Total product quantity". A filter on the condition looks at the product of the dish.
 *
 * `DishGoodsRuleSubscriber` puts it around these conditions when a rule is loaded.
 */
final class DishGoodsRule extends Rule
{
    public function __construct(protected Rule $condition)
    {
        parent::__construct();
    }

    #[\Override]
    public function getName(): string
    {
        return $this->condition->getName();
    }

    #[\Override]
    public function getConstraints(): array
    {
        return $this->condition->getConstraints();
    }

    #[\Override]
    public function match(RuleScope $scope): bool
    {
        return $this->condition->match($scope instanceof CartRuleScope ? self::withDishesAsOneItem($scope) : $scope);
    }

    /**
     * @psalm-suppress InternalMethod Conditions take a cart; this one is only read by them
     */
    private static function withDishesAsOneItem(CartRuleScope $scope): CartRuleScope
    {
        $isDish = static fn (LineItem $item): bool => $item->getType() === ContainerLineItemFactory::TYPE && $item->hasChildren();
        $items = $scope->getCart()->getLineItems();
        if ($items->firstWhere($isDish) === null) {
            return $scope;
        }

        $goods = new LineItemCollection();
        foreach ($items as $item) {
            $goods->add($isDish($item) ? DishStandIn::of($item) ?? (clone $item)->setChildren(new LineItemCollection()) : $item);
        }
        $cart = new Cart($scope->getCart()->getToken());
        $cart->setLineItems($goods);

        return new CartRuleScope($cart, $scope->getSalesChannelContext());
    }
}
