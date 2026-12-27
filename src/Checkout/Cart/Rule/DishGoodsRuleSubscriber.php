<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Rule;

use Shopware\Core\Checkout\Cart\Rule\GoodsCountRule;
use Shopware\Core\Checkout\Cart\Rule\GoodsPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemGoodsTotalRule;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Content\Rule\RuleEvents;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\Rule\Container\Container;
use Shopware\Core\Framework\Rule\Container\FilterRule;
use Shopware\Core\Framework\Rule\Rule;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Puts `DishGoodsRule` around the conditions that add goods up, in every rule Shopware loads: for
 * the cart, for promotions and for flows.
 *
 * The rule in the database keeps Shopware's conditions. Taking the place of their services would
 * store the class of this plugin there, and a container still running the version before would
 * write the old one back after the update, for good.
 *
 * @psalm-api
 */
final readonly class DishGoodsRuleSubscriber implements EventSubscriberInterface
{
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        // after Shopware has unserialized the rule (RulePayloadSubscriber, priority 0)
        return [RuleEvents::RULE_LOADED_EVENT => ['wrap', -100]];
    }

    /**
     * @param EntityLoadedEvent<RuleEntity> $event
     *
     * @psalm-suppress InternalMethod setPayload() is how Shopware's own subscriber sets the condition
     */
    public function wrap(EntityLoadedEvent $event): void
    {
        foreach ($event->getEntities() as $rule) {
            $condition = $rule->getPayload();
            if ($condition instanceof Rule) {
                $rule->setPayload(self::wrapped($condition));
            }
        }
    }

    private static function wrapped(Rule $condition): Rule
    {
        if (($condition instanceof Container || $condition instanceof FilterRule) && $condition->getRules() !== []) {
            $condition->setRules(array_map(self::wrapped(...), $condition->getRules()));
        }

        return $condition instanceof GoodsPriceRule || $condition instanceof GoodsCountRule || $condition instanceof LineItemGoodsTotalRule
            ? new DishGoodsRule($condition)
            : $condition;
    }
}
