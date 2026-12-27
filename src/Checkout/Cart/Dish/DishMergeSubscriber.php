<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Dish;

use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use Shopware\Core\Checkout\Cart\Event\BeforeLineItemAddedEvent;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * A dish keeps its line item id when a sold out extra was taken from it. When the guest adds the
 * same configuration again, Shopware only raises the quantity of that line item, and the extra
 * would be missing without a message. So the dish gets the chosen extra back: it is in the cart
 * when it can be bought again, else the calculation takes it out with its message.
 *
 * @psalm-api
 */
final readonly class DishMergeSubscriber implements EventSubscriberInterface
{
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [BeforeLineItemAddedEvent::class => 'addMissingExtras'];
    }

    public function addMissingExtras(BeforeLineItemAddedEvent $event): void
    {
        $added = $event->getLineItem();
        $dish = $event->getCart()->get($added->getId());
        if (!$event->isMerged()
            || $dish === null
            || $dish === $added
            || $dish->getType() !== ContainerLineItemFactory::TYPE
            || $dish->getReferencedId() !== $added->getReferencedId()
        ) {
            return;
        }

        $parts = $dish->getChildren();
        $present = $parts->getReferenceIds();
        $missing = $added->getChildren()->filter(static fn (LineItem $part): bool => !\in_array($part->getReferencedId(), $present, true));
        if ($parts->count() + $missing->count() > ContainerLineItemFactory::MAX_CHILDREN) {
            // Only a client that uses one id for different configurations comes here.
            throw DishLineItemException::invalid('children', 'must have at most ' . ContainerLineItemFactory::MAX_CHILDREN . ' entries');
        }
        foreach ($missing as $part) {
            $id = $parts->has($part->getId()) ? Uuid::randomHex() : $part->getId();
            $parts->add(new LineItem($id, $part->getType(), $part->getReferencedId(), $dish->getQuantity()));
        }
    }
}
