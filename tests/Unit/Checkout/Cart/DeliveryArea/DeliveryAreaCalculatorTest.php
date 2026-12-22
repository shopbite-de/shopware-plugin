<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\DeliveryArea;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\DeliveryArea\DeliveryAreaCalculator;
use ShopBite\Checkout\Cart\DeliveryArea\TaxRate;
use ShopBite\DeliveryArea\DeliveryAreaCollection;
use ShopBite\DeliveryArea\DeliveryAreaEntity;
use ShopBite\DeliveryArea\DeliveryAreaMatcher;
use ShopBite\DeliveryArea\DeliveryAreas;
use ShopBite\DeliveryArea\DeliveryDestination;
use ShopBite\Fulfillment\ShippingMethodFulfillment;
use ShopBite\Tests\Unit\DeliveryArea\DeliveryAreaFixtures;
use ShopBite\Tests\Unit\DeliveryArea\DeliveryAreaMatcherTest;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryCalculator;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryProcessor;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryDate;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryInformation;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPosition;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPositionCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\GrossPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\NetPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\PriceSelector;
use Shopware\Core\Checkout\Cart\Price\QuantityPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceCollection;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Runs Shopware's own calculators, so the amounts are those of a real cart.
 */
#[CoversClass(DeliveryAreaCalculator::class)]
#[CoversClass(TaxRate::class)]
#[UsesClass(DeliveryAreas::class)]
#[UsesClass(DeliveryAreaMatcher::class)]
#[UsesClass(DeliveryAreaEntity::class)]
#[UsesClass(DeliveryAreaCollection::class)]
#[UsesClass(DeliveryDestination::class)]
#[UsesClass(ShippingMethodFulfillment::class)]
#[AllowMockObjectsWithoutExpectations]
class DeliveryAreaCalculatorTest extends TestCase
{
    use DeliveryAreaFixtures;

    private const float METHOD_PRICE = 9.9;

    private QuantityPriceCalculator $priceCalculator;

    protected function setUp(): void
    {
        $rounding = new CashRounding();
        $taxes = new TaxCalculator();
        $this->priceCalculator = new QuantityPriceCalculator(new GrossPriceCalculator($taxes, $rounding), new NetPriceCalculator($taxes, $rounding));
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]], 0.0, 2.5)];
    }

    public function testFeeIsTheShippingCostWithTheTaxesOfTheGoods(): void
    {
        $costs = $this->shippingCosts($this->location('12345'));

        $this->assertSame(2.5, $costs->getTotalPrice());
        // 7 % included: 2.50 - 2.50 / 1.07
        $this->assertSame([7.0], $this->rates($costs));
        $this->assertSame(0.16, round($costs->getCalculatedTaxes()->getAmount(), 2));
    }

    public function testNetPricesGetTheNetAmountOfTheGrossFee(): void
    {
        $costs = $this->shippingCosts($this->location('12345'), taxState: CartPrice::TAX_STATE_NET);

        $this->assertSame(2.34, $costs->getTotalPrice());
        $this->assertSame(0.16, round($costs->getCalculatedTaxes()->getAmount(), 2));
    }

    public function testTaxFreeCustomersPayTheNetAmountOfTheGrossFee(): void
    {
        $costs = $this->shippingCosts($this->location('12345'), [$this->position(10.0, 7.0, CartPrice::TAX_STATE_FREE)], CartPrice::TAX_STATE_FREE);

        $this->assertSame(2.34, $costs->getTotalPrice());
        $this->assertCount(0, $costs->getCalculatedTaxes());

        $mixed = [$this->position(10.0, 7.0, CartPrice::TAX_STATE_FREE), $this->position(10.0, 19.0, CartPrice::TAX_STATE_FREE)];
        // 2.50 / 1.13
        $this->assertSame(2.21, $this->shippingCosts($this->location('12345'), $mixed, CartPrice::TAX_STATE_FREE)->getTotalPrice());
    }

    public function testMixedTaxRatesAreSplitLikeAnyShippingCost(): void
    {
        $positions = [$this->position(10.0, 7.0), $this->position(10.0, 19.0)];

        $costs = $this->shippingCosts($this->location('12345'), $positions, CartPrice::TAX_STATE_NET);

        $this->assertEqualsCanonicalizing([7.0, 19.0], $this->rates($costs));
        // 2.50 / 1.13
        $this->assertSame(2.21, $costs->getTotalPrice());
        $this->assertSame(2.5, round($costs->getTotalPrice() + $costs->getCalculatedTaxes()->getAmount(), 2));
    }

    public function testFeeOfZeroReplacesThePriceOfTheMethod(): void
    {
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]])];

        $this->assertSame(0.0, $this->shippingCosts($this->location('12345'))->getTotalPrice());
    }

    public function testFeeIsConvertedToTheCurrencyOfTheContext(): void
    {
        $this->assertSame(5.0, $this->shippingCosts($this->location('12345'), currencyFactor: 2.0)->getTotalPrice());
    }

    /**
     * Since Shopware 6.7.17 a customer group can show gross prices derived from the stored net
     * prices and the other way round. The fee is gross for them, too.
     *
     * @param list<float> $rates
     */
    #[DataProvider('derivedPrices')]
    public function testFeeStaysTheSameForGroupsWithDerivedPrices(string $taxState, string $priceBasis, array $rates, float $currencyFactor, float $expected): void
    {
        $costs = $this->shippingCosts(
            $this->location('12345'),
            array_map(fn (float $rate): DeliveryPosition => $this->position(10.0, $rate, $taxState), $rates),
            $taxState,
            currencyFactor: $currencyFactor,
            priceBasis: $priceBasis,
        );

        $this->assertSame($expected, $costs->getTotalPrice());
        $this->assertEqualsCanonicalizing($rates, $this->rates($costs));
    }

    /**
     * @return iterable<string, array{string, string, list<float>, float, float}>
     */
    public static function derivedPrices(): iterable
    {
        yield 'gross from net' => [CartPrice::TAX_STATE_GROSS, 'net', [7.0], 1.0, 2.5];
        yield 'gross from net, mixed tax rates' => [CartPrice::TAX_STATE_GROSS, 'net', [7.0, 19.0], 1.0, 2.5];
        yield 'gross from net, other currency' => [CartPrice::TAX_STATE_GROSS, 'net', [7.0], 2.0, 5.0];
        yield 'net from gross' => [CartPrice::TAX_STATE_NET, 'gross', [7.0], 1.0, 2.34];
        yield 'net from gross, mixed tax rates' => [CartPrice::TAX_STATE_NET, 'gross', [7.0, 19.0], 1.0, 2.21];
        yield 'net from gross, other currency' => [CartPrice::TAX_STATE_NET, 'gross', [7.0], 2.0, 4.67];
    }

    public function testProductsWithFreeDeliveryStayFree(): void
    {
        foreach ([CartPrice::TAX_STATE_GROSS, CartPrice::TAX_STATE_NET, CartPrice::TAX_STATE_FREE] as $taxState) {
            $positions = [$this->position(10.0, 7.0, $taxState, freeDelivery: true)];

            $this->assertSame(0.0, $this->shippingCosts($this->location('12345'), $positions, $taxState)->getTotalPrice(), $taxState);
        }
    }

    public function testPriceOfTheMethodAppliesWithoutAnArea(): void
    {
        $this->assertSame(self::METHOD_PRICE, $this->shippingCosts($this->location('99999'))->getTotalPrice());
        $this->assertSame(self::METHOD_PRICE, $this->shippingCosts($this->locationWithoutAddress())->getTotalPrice());
        $this->assertSame(self::METHOD_PRICE, $this->shippingCosts($this->location('12345'), fulfillment: 'pickup')->getTotalPrice());

        $this->enabled = false;
        $this->assertSame(self::METHOD_PRICE, $this->shippingCosts($this->location('12345'))->getTotalPrice());

        $this->enabled = true;
        $this->areas = [];
        $this->assertSame(self::METHOD_PRICE, $this->shippingCosts($this->location('12345'))->getTotalPrice());
    }

    public function testCostsEnteredInTheAdministrationStay(): void
    {
        $cart = new Cart('token');
        $manual = new CalculatedPrice(1.0, 1.0, new CalculatedTaxCollection(), new TaxRuleCollection());
        $cart->addExtension(DeliveryProcessor::MANUAL_SHIPPING_COSTS, $manual);

        $this->assertSame(1.0, $this->shippingCosts($this->location('12345'), cart: $cart)->getTotalPrice());
    }

    public function testRecalculatedOrderKeepsItsCosts(): void
    {
        $cart = new Cart('token');
        $cart->setBehavior(new CartBehavior([DeliveryProcessor::SKIP_DELIVERY_PRICE_RECALCULATION => true]));

        $this->assertSame(0.0, $this->shippingCosts($this->location('12345'), cart: $cart)->getTotalPrice());
    }

    /**
     * @param list<DeliveryPosition>|null $positions
     */
    private function shippingCosts(
        ShippingLocation $location,
        ?array $positions = null,
        string $taxState = CartPrice::TAX_STATE_GROSS,
        string $fulfillment = 'delivery',
        float $currencyFactor = 1.0,
        ?Cart $cart = null,
        ?string $priceBasis = null,
    ): CalculatedPrice {
        $delivery = $this->delivery($location, $fulfillment, new DeliveryPositionCollection($positions ?? [$this->position(10.0, 7.0)]));
        $method = clone $delivery->getShippingMethod();
        $price = new ShippingMethodPriceEntity();
        $price->setId('own');
        $price->setUniqueIdentifier('own');
        $price->setCurrencyPrice(new PriceCollection([new Price(Defaults::CURRENCY, self::METHOD_PRICE, self::METHOD_PRICE, false)]));
        $method->setPrices(new ShippingMethodPriceCollection([$price]));
        $key = DeliveryProcessor::buildKey($method->getId());
        $data = new CartDataCollection([$key => $method]);

        new DeliveryAreaCalculator(
            $this->coreCalculator(),
            $this->deliveryAreas(),
        )->calculate($data, $cart ?? new Cart('token'), new DeliveryCollection([$delivery]), $this->context($taxState, currencyFactor: $currencyFactor, priceBasis: $priceBasis));

        $this->assertSame($method, $data->get($key), 'the shipping method keeps its own prices');

        return $delivery->getShippingCosts();
    }

    /**
     * Shopware's calculator of the installed version: 6.7.17 and newer take a price selector.
     */
    private function coreCalculator(): DeliveryCalculator
    {
        $arguments = [$this->priceCalculator, new PercentageTaxRuleBuilder(), new CashRounding()];
        if (class_exists(PriceSelector::class)) {
            $arguments[] = new PriceSelector(new TaxCalculator(), new ExtensionDispatcher(new EventDispatcher()));
        }

        return new DeliveryCalculator(...$arguments);
    }

    private function position(float $price, float $taxRate, string $taxState = CartPrice::TAX_STATE_GROSS, bool $freeDelivery = false): DeliveryPosition
    {
        $item = new LineItem('item-' . $taxRate, LineItem::PRODUCT_LINE_ITEM_TYPE, null);
        $item->setDeliveryInformation(new DeliveryInformation(10, 0.0, $freeDelivery));
        $item->setPayloadValue('taxId', (string) $taxRate);
        $calculated = $this->priceCalculator->calculate(
            new QuantityPriceDefinition($price, new TaxRuleCollection([new TaxRule($taxRate)])),
            $this->context($taxState),
        );
        $item->setPrice($calculated);

        return new DeliveryPosition($item->getId(), $item, 1, $calculated, new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()));
    }

    /**
     * @return list<float>
     */
    private function rates(CalculatedPrice $costs): array
    {
        return array_values($costs->getCalculatedTaxes()->map(static fn ($tax): float => $tax->getTaxRate()));
    }

    public function testDeliveryWithoutAreaIsHandedOnUnchanged(): void
    {
        $this->enabled = false;
        $delivery = $this->delivery($this->location('12345'));
        $inner = $this->createMock(DeliveryCalculator::class);
        $inner->expects($this->once())->method('calculate')
            ->with($this->anything(), $this->anything(), $this->callback(static fn (DeliveryCollection $deliveries): bool => $deliveries->first() === $delivery));

        new DeliveryAreaCalculator($inner, $this->deliveryAreas())->calculate(new CartDataCollection(), new Cart('token'), new DeliveryCollection([$delivery]), $this->context());

        $this->assertInstanceOf(Delivery::class, $delivery);
    }
}
