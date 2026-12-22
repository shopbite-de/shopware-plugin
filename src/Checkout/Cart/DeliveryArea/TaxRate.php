<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\DeliveryArea;

use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Effective tax rates (0.07 = 7 %) to convert between net and gross.
 */
final readonly class TaxRate
{
    /**
     * Rules of net prices: their percentages are shares of the net amount.
     */
    public static function ofRules(TaxRuleCollection $rules): float
    {
        $rate = 0.0;
        foreach ($rules as $rule) {
            $rate += $rule->getTaxRate() / 100.0 * $rule->getPercentage() / 100.0;
        }

        return $rate;
    }

    /**
     * Rules of gross prices: their percentages are shares of the gross amount.
     */
    public static function ofGrossRules(TaxRuleCollection $rules): float
    {
        $containedTax = 0.0;
        foreach ($rules as $rule) {
            $containedTax += $rule->getPercentage() / 100.0 * $rule->getTaxRate() / (100.0 + $rule->getTaxRate());
        }

        return 1.0 / (1.0 - $containedTax) - 1.0;
    }

    /**
     * The average rate of the goods, weighted by price. For tax-free customers Shopware removes the
     * tax rules from every price of the cart, so they come from the tax of the products. Discounts
     * have none and lower all rates alike, containers are counted by their children.
     */
    public static function ofTaxFreeGoods(LineItemCollection $goods, SalesChannelContext $context): float
    {
        $total = $tax = 0.0;
        foreach ($goods->getFlat() as $item) {
            $taxId = $item->getPayload()['taxId'] ?? null;
            if (\is_string($taxId)) {
                $price = $item->getPrice()?->getTotalPrice() ?? 0.0;
                $total += $price;
                $tax += $price * self::ofRules($context->buildTaxRules($taxId));
            }
        }

        return $total > 0.0 ? $tax / $total : 0.0;
    }
}
