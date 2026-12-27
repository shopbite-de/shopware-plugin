<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Rule;

use Shopware\Core\Checkout\Cart\AbstractRuleLoader;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Framework\Context;

/**
 * Puts `DishGoodsRule` around the conditions that add goods up, in the rules for the cart, its
 * deliveries and flows.
 *
 * Shopware caches these rules, and `rule.loaded` does not fire for cached ones. During an update
 * a process of the version before can fill the cache without the wrapper, so this decorator has
 * to be outside `CachedRuleLoader`.
 *
 * @psalm-api
 */
final class DishGoodsRuleLoader extends AbstractRuleLoader
{
    public function __construct(private readonly AbstractRuleLoader $inner)
    {
    }

    #[\Override]
    public function getDecorated(): AbstractRuleLoader
    {
        return $this->inner;
    }

    #[\Override]
    public function load(Context $context): RuleCollection
    {
        $rules = $this->inner->load($context);
        DishGoodsRule::putInto($rules);

        return $rules;
    }
}
