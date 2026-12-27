<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Promotion;

use PHPUnit\Framework\MockObject\Stub;
use ShopBite\Checkout\Cart\Promotion\DishCartScopeDiscountPackager;
use ShopBite\Checkout\Cart\Promotion\DishPackageRules;
use ShopBite\Checkout\Cart\Promotion\DishPromotionProcessor;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartProcessorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\Group\LineItemGroupBuilder;
use Shopware\Core\Checkout\Cart\LineItem\Group\LineItemGroupServiceRegistry;
use Shopware\Core\Checkout\Cart\LineItem\Group\Packager\LineItemGroupCountPackager;
use Shopware\Core\Checkout\Cart\LineItem\Group\ProductLineItemProvider;
use Shopware\Core\Checkout\Cart\LineItem\Group\RulesMatcher\AnyRuleLineItemMatcher;
use Shopware\Core\Checkout\Cart\LineItem\Group\RulesMatcher\AnyRuleMatcher;
use Shopware\Core\Checkout\Cart\LineItem\Group\Sorter\LineItemGroupPriceAscSorter;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItemQuantitySplitter;
use Shopware\Core\Checkout\Cart\Price\AbsolutePriceCalculator;
use Shopware\Core\Checkout\Cart\Price\AmountCalculator;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\CurrencyPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\GrossPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\NetPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\PercentagePriceCalculator;
use Shopware\Core\Checkout\Cart\Price\QuantityPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\AbsolutePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PercentagePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Processor\ContainerCartProcessor;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Composition\DiscountCompositionBuilder;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\AdvancedPackageFilter;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\AdvancedPackagePicker;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\AdvancedPackageRules;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\FilterServiceRegistry;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\Picker\HorizontalPicker;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\Picker\VerticalPicker;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\Sorter\FilterSorterPriceAsc;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\Sorter\FilterSorterPriceDesc;
use Shopware\Core\Checkout\Promotion\Cart\Discount\ScopePackager\CartScopeDiscountPackager;
use Shopware\Core\Checkout\Promotion\Cart\Discount\ScopePackager\SetGroupScopeDiscountPackager;
use Shopware\Core\Checkout\Promotion\Cart\Discount\ScopePackager\SetScopeDiscountPackager;
use Shopware\Core\Checkout\Promotion\Cart\PromotionCalculator;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Shopware's promotion services wired as in its container, once as delivered and once with the
 * decorators of this plugin, and the carts they run on. No part of the calculation is stubbed,
 * only the sales channel context.
 */
trait PromotionServices
{
    private const array FILTER_ALL = ['considerAdvancedRules' => true, 'sorterKey' => 'PRICE_ASC', 'applierKey' => 'ALL', 'usageKey' => 'ALL', 'pickerKey' => 'VERTICAL'];
    private const array FILTER_CHEAPEST = ['considerAdvancedRules' => true, 'sorterKey' => 'PRICE_ASC', 'applierKey' => '1', 'usageKey' => '1', 'pickerKey' => 'VERTICAL'];
    private const array FILTER_DEAREST = ['considerAdvancedRules' => true, 'sorterKey' => 'PRICE_DESC', 'applierKey' => '1', 'usageKey' => '1', 'pickerKey' => 'VERTICAL'];

    private function quantityPrices(): QuantityPriceCalculator
    {
        $rounding = new CashRounding();
        $taxes = new TaxCalculator();

        return new QuantityPriceCalculator(new GrossPriceCalculator($taxes, $rounding), new NetPriceCalculator($taxes, $rounding));
    }

    private function percentagePrices(): PercentagePriceCalculator
    {
        return new PercentagePriceCalculator(new CashRounding(), $this->quantityPrices(), new PercentageTaxRuleBuilder());
    }

    private function amounts(): AmountCalculator
    {
        return new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
    }

    private function containers(): ContainerCartProcessor
    {
        return new ContainerCartProcessor($this->percentagePrices(), $this->quantityPrices(), $this->createStub(CurrencyPriceCalculator::class));
    }

    private function promotions(bool $decorated, ?CartProcessorInterface $containers = null): CartProcessorInterface
    {
        $splitter = new LineItemQuantitySplitter($this->quantityPrices());
        $filters = new FilterServiceRegistry([new FilterSorterPriceAsc(), new FilterSorterPriceDesc()], [new VerticalPicker(), new HorizontalPicker()]);
        $groups = new LineItemGroupBuilder(
            new LineItemGroupServiceRegistry([new LineItemGroupCountPackager()], [new LineItemGroupPriceAscSorter()]),
            new AnyRuleMatcher(new AnyRuleLineItemMatcher()),
            $splitter,
            new ProductLineItemProvider(),
        );
        $cartPackager = new CartScopeDiscountPackager();

        $processor = new PromotionProcessor(new PromotionCalculator(
            $this->amounts(),
            new AbsolutePriceCalculator($this->quantityPrices(), new PercentageTaxRuleBuilder()),
            $groups,
            new DiscountCompositionBuilder(),
            new AdvancedPackageFilter($filters),
            new AdvancedPackagePicker($filters),
            $decorated ? new DishPackageRules(new AdvancedPackageRules()) : new AdvancedPackageRules(),
            $splitter,
            $this->percentagePrices(),
            $decorated ? new DishCartScopeDiscountPackager($cartPackager) : $cartPackager,
            new SetGroupScopeDiscountPackager($groups),
            new SetScopeDiscountPackager($groups),
        ), $groups);

        return $decorated
            ? new DishPromotionProcessor($processor, $containers ?? $this->containers(), $this->amounts(), new PercentageTaxRuleBuilder())
            : $processor;
    }

    private function context(string $taxState = CartPrice::TAX_STATE_GROSS, float $interval = 0.01): SalesChannelContext&Stub
    {
        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getTaxState')->willReturn($taxState);
        $context->method('getItemRounding')->willReturn(new CashRoundingConfig(2, $interval, true));
        $context->method('getTotalRounding')->willReturn(new CashRoundingConfig(2, $interval, true));
        $context->method('getTaxCalculationType')->willReturn('horizontal');

        return $context;
    }

    /**
     * Calculates a cart in the order of Shopware's cart processors: products (priority 5000),
     * promotions (4900), containers (3800), with the amount of the cart after each of them.
     *
     * @param list<LineItem> $items
     * @param list<LineItem> $discounts
     */
    private function calculate(bool $decorated, array $items, array $discounts, ?SalesChannelContext $context = null, ?CartBehavior $behavior = null): Cart
    {
        $context ??= $this->context();
        $behavior ??= new CartBehavior();
        $data = new CartDataCollection();
        if ($discounts !== []) {
            $data->set(PromotionProcessor::DATA_KEY, new LineItemCollection($discounts));
        }

        $original = new Cart('test');
        $original->setLineItems(new LineItemCollection($items));
        $cart = new Cart('test');
        $cart->setBehavior($behavior);
        $cart->setData($data);

        foreach ($items as $item) {
            if ($item->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE) {
                $definition = $item->getPriceDefinition();
                \assert($definition instanceof QuantityPriceDefinition);
                $item->setPrice($this->quantityPrices()->calculate($definition, $context));
                $cart->add($item);
            }
        }
        $this->setAmount($cart, $context);
        foreach ([$this->promotions($decorated), $this->containers()] as $processor) {
            $processor->process($data, $original, $cart, $context, $behavior);
            $this->setAmount($cart, $context);
        }

        return $cart;
    }

    private function setAmount(Cart $cart, SalesChannelContext $context): void
    {
        $cart->setPrice($this->amounts()->calculate($cart->getLineItems()->getPrices(), $cart->getDeliveries()->getShippingCosts(), $context));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function plain(string $id, float $price, int $quantity = 1, int $taxRate = 7, array $payload = []): LineItem
    {
        $item = new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE, md5($id), $quantity);
        $item->setStackable(true);
        $item->setLabel($id);
        $item->setPayload($payload);
        $item->setPriceDefinition(new QuantityPriceDefinition($price, new TaxRuleCollection([new TaxRule($taxRate)]), $quantity));

        return $item;
    }

    /**
     * A dish in a configuration, as ContainerLineItemFactory and DishLineItemCollector leave it.
     */
    private function configured(string $id, int $quantity, LineItem $main, LineItem ...$extras): LineItem
    {
        $dish = new LineItem($id, LineItem::CONTAINER_LINE_ITEM, $main->getReferencedId(), $quantity);
        $dish->setStackable(true);
        $dish->setLabel($id);
        $dish->setPayload(['productNumber' => 'SW-1', 'without' => []]);
        $dish->setChildren(new LineItemCollection([$main, ...$extras]));

        return $dish;
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $payload
     */
    private function discount(string $type, float $value, ?Rule $restriction = null, array $filter = [], string $id = 'voucher', array $payload = [], ?Rule $requirement = null): LineItem
    {
        $item = new LineItem($id, LineItem::PROMOTION_LINE_ITEM_TYPE, 'CODE-' . $id);
        $item->setLabel($id);
        $item->setGood(false);
        $item->setRequirement($requirement);
        $item->setPriceDefinition($type === 'percentage'
            ? new PercentagePriceDefinition(-$value, $restriction)
            : new AbsolutePriceDefinition(-$value, $restriction));
        $item->setPayload([
            'promotionId' => 'promotion-' . $id,
            'discountId' => $id,
            'discountType' => $type,
            'discountScope' => 'cart',
            'code' => 'CODE-' . $id,
            'priority' => 1,
            'exclusions' => [],
            'preventCombination' => false,
            'maxValue' => '',
            'setGroups' => [],
            'groupId' => '',
            'filter' => $filter !== [] ? $filter : ($restriction === null ? [] : self::FILTER_ALL),
            ...$payload,
        ]);

        return $item;
    }

    private function discountOf(Cart $cart, string $id = 'voucher'): float
    {
        return $cart->get($id)?->getPrice()?->getTotalPrice() ?? 0.0;
    }

    /**
     * @return array<string, array{float, float}> tax rate => [tax, gross amount it is part of]
     */
    private function taxesOf(Cart $cart, string $id = 'voucher'): array
    {
        $taxes = [];
        foreach ($cart->get($id)?->getPrice()?->getCalculatedTaxes() ?? [] as $tax) {
            $taxes[(string) $tax->getTaxRate()] = [$tax->getTax(), $tax->getPrice()];
        }
        ksort($taxes);

        return $taxes;
    }
}
