<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Rule;

use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Content\Rule\RuleEvents;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Puts `DishGoodsRule` around the conditions that add goods up, in every rule read from the
 * database: promotions load their conditions this way. The cart takes its rules from a cache, see
 * `DishGoodsRuleLoader`.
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
     */
    public function wrap(EntityLoadedEvent $event): void
    {
        DishGoodsRule::putInto($event->getEntities());
    }
}
