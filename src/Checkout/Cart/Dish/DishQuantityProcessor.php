<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Dish;

use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartDataCollectorInterface;
use Shopware\Core\Checkout\Cart\CartProcessorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\QuantityInformation;
use Shopware\Core\Content\Product\Cart\ProductCartProcessor;
use Shopware\Core\Content\Product\Cart\ProductOutOfStockError;
use Shopware\Core\Content\Product\Cart\PurchaseStepsError;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Keeps a configured dish and its parts (the product and its extras) at one quantity when a part
 * has a limited stock, a minimum or maximum purchase or purchase steps.
 *
 * Shopware's product collector checks every part on its own: it changes the quantity of the part
 * or takes a sold out part away, each with its cart message. It throws for a part that is not
 * stackable, so the parts are stackable while it runs, also those of carts stored before.
 *
 * Afterwards the dish gets the quantity all parts allow, chosen as Shopware does for one product:
 * the highest one up to the wanted quantity, else the lowest one above it. An extra that fits no
 * quantity of the dish counts as sold out. The result meets every limit, so the next calculation
 * changes nothing.
 *
 * The parts of a changed dish are loaded again like a changed plain product, because their prices
 * may depend on the quantity.
 *
 * @psalm-api
 */
final readonly class DishQuantityProcessor implements CartDataCollectorInterface, CartProcessorInterface
{
    /**
     * @psalm-suppress PossiblyUnusedMethod Constructed by the container
     */
    public function __construct(private CartDataCollectorInterface&CartProcessorInterface $inner)
    {
    }

    #[\Override]
    public function collect(CartDataCollection $data, Cart $original, SalesChannelContext $context, CartBehavior $behavior): void
    {
        $dishes = $original->getLineItems()->filterType(ContainerLineItemFactory::TYPE);
        if ($dishes->count() === 0 || $behavior->hasPermission(ProductCartProcessor::SKIP_PRODUCT_STOCK_VALIDATION)) {
            $this->inner->collect($data, $original, $context, $behavior);

            return;
        }

        $wanted = [];
        foreach ($original->getLineItems()->getFlat() as $item) {
            $wanted[] = [$item, $item->getQuantity()];
        }
        $fixed = [];
        foreach ($dishes as $dish) {
            // Dishes added before the referenced id was set: the product is the first child. Once
            // it is sold out, the first child would be an extra.
            $dish->setReferencedId($dish->getReferencedId() ?? $dish->getChildren()->first()?->getReferencedId());
            foreach ($dish->getChildren()->filterType(LineItem::PRODUCT_LINE_ITEM_TYPE) as $part) {
                if ($dish->isModified()) {
                    // Shopware marks only the dish when its quantity changes, and loads products
                    // again only for marked line items: a part would keep its graduated price.
                    $part->markModified();
                }
                if (!$part->isStackable()) {
                    $part->setStackable(true);
                    $fixed[] = $part;
                }
            }
        }

        try {
            $this->inner->collect($data, $original, $context, $behavior);

            $adjusted = [];
            foreach ($wanted as [$item, $quantity]) {
                $message = self::adjustment($item, $quantity);
                if ($message !== null) {
                    $adjusted[$message][] = $item;
                }
            }
            foreach ($dishes as $dish) {
                foreach ($this->bringInStep($dish, $original) as $part) {
                    $adjusted = self::withdraw($part, $adjusted, $original);
                }
            }
        } finally {
            foreach ($fixed as $part) {
                $part->setStackable(false);
            }
        }
    }

    #[\Override]
    public function process(CartDataCollection $data, Cart $original, Cart $toCalculate, SalesChannelContext $context, CartBehavior $behavior): void
    {
        $this->inner->process($data, $original, $toCalculate, $context, $behavior);
    }

    /**
     * Id of the message with which Shopware changed the quantity of a product, null when it did not.
     */
    private static function adjustment(LineItem $item, int $wanted): ?string
    {
        $limit = $item->getQuantityInformation();
        if ($limit === null || $item->getQuantity() === $wanted) {
            return null;
        }

        return match (true) {
            ($limit->getMaxPurchase() ?? 0) < $wanted => 'product-stock-reached',
            $wanted < $limit->getMinPurchase() => 'min-order-quantity',
            default => 'purchase-steps-quantity',
        } . (string) $item->getReferencedId();
    }

    /**
     * Takes back the message about the quantity of a part that is not in the cart any more, unless
     * another line item has the same one.
     *
     * @param array<string, list<LineItem>> $adjusted message id => line items
     *
     * @return array<string, list<LineItem>>
     */
    private static function withdraw(LineItem $part, array $adjusted, Cart $cart): array
    {
        foreach ($adjusted as $message => $items) {
            if (!\in_array($part, $items, true)) {
                continue;
            }
            $adjusted[$message] = array_values(array_filter($items, static fn (LineItem $item): bool => $item !== $part));
            if ($adjusted[$message] === []) {
                $cart->getErrors()->remove($message);
            }
        }

        return $adjusted;
    }

    /**
     * @return list<LineItem> the parts that are not bought
     */
    private function bringInStep(LineItem $dish, Cart $cart): array
    {
        $parts = $dish->getChildren()->filterType(LineItem::PRODUCT_LINE_ITEM_TYPE);
        if (!\in_array($dish->getReferencedId(), $parts->getReferenceIds(), true)) {
            // The product is gone, and DishLineItemCollector takes the dish away.
            return array_values($parts->getElements());
        }

        $gone = [];
        $wanted = $dish->getQuantity();
        $quantity = $wanted;
        $limits = [];
        $reported = [];
        // The product comes first, so an extra never costs the guest the dish.
        foreach ($parts as $part) {
            $limit = $part->getQuantityInformation();
            if ($limit !== null) {
                $allowed = self::allowedQuantity($wanted, [...$limits, $limit]);
                if ($allowed === null) {
                    $dish->getChildren()->remove($part->getId());
                    $gone[] = $part;
                    $cart->addErrors(new ProductOutOfStockError((string) $part->getReferencedId(), (string) $part->getLabel()));

                    continue;
                }
                $limits[] = $limit;
                $quantity = $allowed;
            }
            $reported[] = $part->getQuantity();
        }

        $parts = $dish->getChildren()->filterType(LineItem::PRODUCT_LINE_ITEM_TYPE);
        foreach ($parts as $part) {
            if ($part->getQuantity() !== $wanted) {
                // Back to the quantity of the dish, which scales its parts below.
                $part->setQuantity($wanted);
            }
            if ($quantity !== $wanted) {
                // Loads the product again: its price may depend on the quantity.
                $part->markModified();
            }
        }
        if ($quantity === $wanted) {
            return $gone;
        }

        $main = $parts->first();
        if ($main !== null && !\in_array($quantity, $reported, true)) {
            // Only the limits of several parts together lead to this quantity.
            $cart->addErrors(new PurchaseStepsError((string) $main->getReferencedId(), (string) $main->getLabel(), $quantity));
        }
        $dish->setQuantity($quantity);

        return $gone;
    }

    /**
     * @param non-empty-list<QuantityInformation> $limits
     */
    private static function allowedQuantity(int $wanted, array $limits): ?int
    {
        $lowest = 1;
        $highest = \PHP_INT_MAX;
        foreach ($limits as $limit) {
            $lowest = max($lowest, $limit->getMinPurchase());
            $highest = min($highest, $limit->getMaxPurchase() ?? 0);
        }

        for ($quantity = min($wanted, $highest); $quantity >= $lowest; --$quantity) {
            if (self::fitsSteps($quantity, $limits)) {
                return $quantity;
            }
        }
        for ($quantity = max($wanted + 1, $lowest); $quantity <= $highest; ++$quantity) {
            if (self::fitsSteps($quantity, $limits)) {
                return $quantity;
            }
        }

        return null;
    }

    /**
     * @param non-empty-list<QuantityInformation> $limits
     */
    private static function fitsSteps(int $quantity, array $limits): bool
    {
        foreach ($limits as $limit) {
            if (($quantity - $limit->getMinPurchase()) % max(1, $limit->getPurchaseSteps() ?? 1) !== 0) {
                return false;
            }
        }

        return true;
    }
}
