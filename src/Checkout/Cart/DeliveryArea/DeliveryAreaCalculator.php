<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\DeliveryArea;

use ShopBite\DeliveryArea\DeliveryAreas;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryCalculator;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryProcessor;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceCollection;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Makes the fee of the delivery area the shipping cost of a delivery to that area.
 *
 * Shopware calculates it: for the duration of the core calculation the fee is the only price of
 * the shipping method, so taxes, rounding, currency, free products and later shipping discounts
 * work as with any shipping price. The fee is entered gross; the matching net amount follows from
 * the tax rules the core calculation chose for this delivery. Tax-free customers have no such
 * rules, there it follows from the average tax rate of the goods. The price carries both amounts,
 * because the customer group decides which one Shopware 6.7.17 and newer start from: they can
 * derive gross prices from the net amount and net prices from the gross amount.
 *
 * Unchanged: deliveries without an area (see DeliveryAreas), shipping costs entered by hand in
 * the administration and the recalculation of existing orders.
 *
 * @psalm-api
 */
final class DeliveryAreaCalculator extends DeliveryCalculator
{
    public function __construct(
        private readonly DeliveryCalculator $inner,
        private readonly DeliveryAreas $deliveryAreas,
    ) {
    }

    #[\Override]
    public function calculate(CartDataCollection $data, Cart $cart, DeliveryCollection $deliveries, SalesChannelContext $context): void
    {
        foreach ($deliveries as $delivery) {
            $fee = self::hasFixedCosts($cart, $delivery) ? null : $this->deliveryAreas->destination($delivery, $data, $context)?->area?->getDeliveryFee();
            if ($fee === null) {
                $this->inner->calculate($data, $cart, new DeliveryCollection([$delivery]), $context);

                continue;
            }

            $this->calculateWithPrice($fee, $fee, $data, $cart, $delivery, $context);
            $rules = $delivery->getShippingCosts()->getTaxRules();
            $rate = match ($context->getTaxState()) {
                CartPrice::TAX_STATE_GROSS => TaxRate::ofGrossRules($rules),
                CartPrice::TAX_STATE_FREE => TaxRate::ofTaxFreeGoods($delivery->getPositions()->getLineItems(), $context),
                default => TaxRate::ofRules($rules),
            };
            $delivery->setShippingCosts(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()));
            $this->calculateWithPrice($fee, $fee / (1.0 + $rate), $data, $cart, $delivery, $context);
        }
    }

    /**
     * Costs the core calculation keeps instead of the shipping method's prices.
     */
    private static function hasFixedCosts(Cart $cart, Delivery $delivery): bool
    {
        return $cart->getExtension(DeliveryProcessor::MANUAL_SHIPPING_COSTS) instanceof CalculatedPrice
            || $cart->getBehavior()?->hasPermission(DeliveryProcessor::SKIP_DELIVERY_PRICE_RECALCULATION)
            || $delivery->getShippingCosts()->getUnitPrice() > 0;
    }

    private function calculateWithPrice(float $gross, float $net, CartDataCollection $data, Cart $cart, Delivery $delivery, SalesChannelContext $context): void
    {
        $price = new ShippingMethodPriceEntity();
        $price->setId(Uuid::randomHex());
        $price->setCalculation(DeliveryCalculator::CALCULATION_BY_LINE_ITEM_COUNT);
        $price->setCurrencyPrice(new PriceCollection([new Price(Defaults::CURRENCY, $net, $gross, false)]));

        $key = DeliveryProcessor::buildKey($delivery->getShippingMethod()->getId());
        $configured = $data->get($key);
        $method = $configured instanceof ShippingMethodEntity ? clone $configured : clone $delivery->getShippingMethod();
        $method->setPrices(new ShippingMethodPriceCollection([$price]));

        $data->set($key, $method);
        try {
            $this->inner->calculate($data, $cart, new DeliveryCollection([$delivery]), $context);
        } finally {
            $data->set($key, $configured);
        }
    }
}
