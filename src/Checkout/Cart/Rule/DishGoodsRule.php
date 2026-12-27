<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Rule;

use ShopBite\Checkout\Cart\Dish\DishStandIn;
use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Rule\CartRuleScope;
use Shopware\Core\Checkout\Cart\Rule\GoodsCountRule;
use Shopware\Core\Checkout\Cart\Rule\GoodsPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemGoodsTotalRule;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Rule\Container\Container;
use Shopware\Core\Framework\Rule\Container\FilterRule;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Rule\RuleScope;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Shows a condition that adds goods up every configured dish as one item: its product, with the
 * quantity and the full price of the dish. Shopware goes through all levels of the cart, and the
 * price of a container is the sum of its children, so it counts them twice.
 *
 * So a configured dish is one item for "Number of distinct products" and as many as its quantity
 * for "Total product quantity". A filter on the condition looks at the product of the dish.
 *
 * `putInto()` puts it around these conditions, for `DishGoodsRuleSubscriber` and
 * `DishGoodsRuleLoader`, which both see the rules of the cart.
 */
final class DishGoodsRule extends Rule
{
    public function __construct(protected Rule $condition)
    {
        parent::__construct();
    }

    /**
     * Changes the rules in place: script conditions in them hold services, so they must not be
     * copied. Doing it again changes nothing, so rules may be shared or come wrapped from a cache.
     *
     * @param iterable<RuleEntity> $rules
     *
     * @psalm-suppress InternalMethod setPayload() is how Shopware's own subscriber sets the condition
     */
    public static function putInto(iterable $rules): void
    {
        foreach ($rules as $rule) {
            $condition = $rule->getPayload();
            if ($condition instanceof Rule) {
                $rule->setPayload(self::wrapped($condition));
            }
        }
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

    private static function wrapped(Rule $condition): Rule
    {
        if (($condition instanceof Container || $condition instanceof FilterRule) && $condition->getRules() !== []) {
            $condition->setRules(array_map(self::wrapped(...), $condition->getRules()));
        }

        return $condition instanceof GoodsPriceRule || $condition instanceof GoodsCountRule || $condition instanceof LineItemGoodsTotalRule
            ? new self($condition)
            : $condition;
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
            if ($isDish($item)) {
                $item = DishStandIn::of($item) ?? (clone $item)->setChildren(new LineItemCollection());
            }
            if ($goods->has($item->getId())) {
                // A collection adds the quantity of an equal id to the item it has, here one of the real cart.
                $item = (clone $item)->setId(Uuid::randomHex());
            }
            $goods->add($item);
        }
        $cart = new Cart($scope->getCart()->getToken());
        $cart->setLineItems($goods);

        return new CartRuleScope($cart, $scope->getSalesChannelContext());
    }
}
