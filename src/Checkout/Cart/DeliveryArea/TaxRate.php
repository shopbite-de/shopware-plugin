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
    public static function ofRules(TaxRuleCollection $rules): float
    {
        $rate = 0.0;
        foreach ($rules as $rule) {
            $rate += $rule->getTaxRate() / 100.0 * $rule->getPercentage() / 100.0;
        }

        return $rate;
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
