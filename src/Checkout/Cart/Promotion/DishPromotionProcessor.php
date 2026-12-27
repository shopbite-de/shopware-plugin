<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Promotion;

use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartProcessorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\AmountCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Framework\Util\FloatComparator;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Lets promotions see configured dishes. Shopware prices containers (processor priority 3800)
 * only after the promotions (4900), so for promotions they are not in the cart at all.
 *
 * While the promotions are calculated, one line item per configured dish stands in for it: the
 * dish itself (product id, category, tags, properties, ...: what conditions look at), under the
 * id, with the quantity and with the full price of the position, extras included. It is taken
 * out again afterwards and Shopware adds the real container later, as always. So nothing counts
 * twice, an extra matches no condition, and a cart without a configured dish is not touched.
 *
 * The stand-in keeps the type container: which discounts take it is decided in
 * `DishCartScopeDiscountPackager`.
 *
 * @psalm-api
 */
final readonly class DishPromotionProcessor implements CartProcessorInterface
{
    public function __construct(
        private CartProcessorInterface $inner,
        private CartProcessorInterface $containerProcessor,
        private AmountCalculator $amountCalculator,
        private PercentageTaxRuleBuilder $taxRuleBuilder,
    ) {
    }

    #[\Override]
    public function process(CartDataCollection $data, Cart $original, Cart $toCalculate, SalesChannelContext $context, CartBehavior $behavior): void
    {
        $standIns = $data->has(PromotionProcessor::DATA_KEY) && !$behavior->hasPermission(PromotionProcessor::SKIP_PROMOTION)
            ? $this->standIns($data, $original, $toCalculate, $context, $behavior)
            : [];
        if ($standIns === []) {
            $this->inner->process($data, $original, $toCalculate, $context, $behavior);

            return;
        }

        try {
            foreach ($standIns as $standIn) {
                $toCalculate->add($standIn);
            }
            // The value of the cart limits a discount and is what conditions compare.
            $toCalculate->setPrice($this->amountCalculator->calculate(
                $toCalculate->getLineItems()->getPrices(),
                $toCalculate->getDeliveries()->getShippingCosts(),
                $context,
            ));

            $this->inner->process($data, $original, $toCalculate, $context, $behavior);
        } finally {
            // A stand-in left behind would swallow the real container, which has the same id.
            foreach ($standIns as $standIn) {
                $toCalculate->getLineItems()->remove($standIn->getId());
            }
        }
    }

    /**
     * @return list<LineItem>
     */
    private function standIns(CartDataCollection $data, Cart $original, Cart $toCalculate, SalesChannelContext $context, CartBehavior $behavior): array
    {
        if ($original->getLineItems()->filterType(ContainerLineItemFactory::TYPE)->count() === 0) {
            return [];
        }

        // Prices the containers of the original cart, as it will again after the promotions.
        $this->containerProcessor->process($data, $original, $toCalculate, $context, $behavior);

        $standIns = [];
        foreach ($toCalculate->getLineItems()->filterType(ContainerLineItemFactory::TYPE) as $dish) {
            $toCalculate->getLineItems()->remove($dish->getId());
            $standIn = $this->standIn($dish, $context);
            if ($standIn !== null) {
                $standIns[] = $standIn;
            }
        }

        return $standIns;
    }

    private function standIn(LineItem $dish, SalesChannelContext $context): ?LineItem
    {
        $price = $dish->getPrice();
        $productId = $dish->getReferencedId();
        if ($price === null || $productId === null) {
            return null;
        }

        foreach ($dish->getChildren() as $child) {
            if ($child->getType() !== LineItem::PRODUCT_LINE_ITEM_TYPE || $child->getReferencedId() !== $productId) {
                continue;
            }

            $standIn = clone $child;
            $standIn->setId($dish->getId());
            $standIn->setType(ContainerLineItemFactory::TYPE);
            $standIn->setGood($dish->isGood());
            $standIn->setStackable(true);
            if ($standIn->getQuantity() !== $dish->getQuantity()) {
                $standIn->setQuantity($dish->getQuantity());
            }
            $standIn->setStackable($dish->isStackable());
            $standIn->setPrice(new CalculatedPrice(
                $this->unitPrice($price, $dish->getQuantity(), $context),
                $price->getTotalPrice(),
                $price->getCalculatedTaxes(),
                // A container only collects the tax rules of its children, each for the full price.
                // Shopware calculates the tax of one unit from them, so they need their shares.
                $this->taxRuleBuilder->buildRules($price),
                $dish->getQuantity(),
                $child->getPrice()?->getReferencePrice(),
                $child->getPrice()?->getListPrice(),
                $child->getPrice()?->getRegulationPrice(),
            ));

            return $standIn;
        }

        return null;
    }

    /**
     * Shopware calculates a discount from the price of one unit. The unit price of a container is
     * the sum of its children's, which would not be its share of the total if a child had a
     * quantity of its own. A safeguard: Shopware changes the quantity of a child alone for limited
     * stock or a minimum purchase, but refuses such a dish (HTTP 400) before it comes to this.
     * Then the price is that share, rounded down: the units together never cost more than the dish.
     */
    private function unitPrice(CalculatedPrice $price, int $quantity, SalesChannelContext $context): float
    {
        if (FloatComparator::equals($price->getUnitPrice() * (float) $quantity, $price->getTotalPrice())) {
            return $price->getUnitPrice();
        }

        $rounding = $context->getItemRounding();
        $step = max($rounding->getInterval(), 10.0 ** (float) -$rounding->getDecimals());

        return floor(round($price->getTotalPrice() / (float) $quantity / $step, 6)) * $step;
    }
}
