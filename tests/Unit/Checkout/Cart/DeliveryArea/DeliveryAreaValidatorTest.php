<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\DeliveryArea;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\DeliveryArea\DeliveryAreaError;
use ShopBite\Checkout\Cart\DeliveryArea\DeliveryAreaValidator;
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
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

#[CoversClass(DeliveryAreaValidator::class)]
#[CoversClass(DeliveryAreaError::class)]
#[CoversClass(TaxRate::class)]
#[UsesClass(DeliveryAreas::class)]
#[UsesClass(DeliveryAreaMatcher::class)]
#[UsesClass(DeliveryAreaEntity::class)]
#[UsesClass(DeliveryAreaCollection::class)]
#[UsesClass(DeliveryDestination::class)]
#[UsesClass(ShippingMethodFulfillment::class)]
#[AllowMockObjectsWithoutExpectations]
class DeliveryAreaValidatorTest extends TestCase
{
    use DeliveryAreaFixtures;

    protected function setUp(): void
    {
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]], 15.0, 2.5)];
    }

    public function testAddressOutsideEveryAreaBlocksTheOrder(): void
    {
        $error = $this->validate($this->delivery($this->location('99999')), 50.0);

        $this->assertInstanceOf(DeliveryAreaError::class, $error);
        $this->assertSame('shopbite-delivery-area-outside', $error->getId());
        $this->assertSame('shopbite-delivery-area-outside', $error->getMessageKey());
        $this->assertTrue($error->blockOrder());
        $this->assertFalse($error->isPersistent());
        $this->assertSame(Error::LEVEL_ERROR, $error->getLevel());
        $this->assertSame(['postalCode' => '99999', 'locality' => 'Musterstadt'], $error->getParameters());
        $this->assertSame('Wir liefern leider nicht nach 99999 Musterstadt.', $error->getMessage());
        $this->assertSame('We do not deliver to 99999 Musterstadt.', $this->validate($this->delivery($this->location('99999')), 50.0, $this->context(locale: 'en-GB'))?->getMessage());
    }

    public function testGoodsBelowTheMinimumBlockTheOrder(): void
    {
        $error = $this->validate($this->delivery($this->location('12345')), 9.5);

        $this->assertInstanceOf(DeliveryAreaError::class, $error);
        $this->assertSame('shopbite-delivery-area-minimum', $error->getId());
        $this->assertTrue($error->blockOrder());
        $this->assertSame([
            'areaId' => 'a',
            'areaName' => 'Area a',
            'postalCode' => '12345',
            'locality' => 'Musterstadt',
            'minimumOrderValue' => 15.0,
            'goodsValue' => 9.5,
            'missingAmount' => 5.5,
        ], $error->getParameters());
        $this->assertSame("Für Lieferungen im Gebiet „Area a“ gilt ein Mindestbestellwert von 15,00\u{a0}€. Es fehlen noch 5,50\u{a0}€.", $error->getMessage());
        $this->assertSame('Deliveries in the area "Area a" have a minimum order value of €15.00. €5.50 is still missing.', $this->validate($this->delivery($this->location('12345')), 9.5, $this->context(locale: 'en-GB'))?->getMessage());
    }

    public function testShippingDoesNotCountTowardsTheMinimum(): void
    {
        $delivery = $this->delivery($this->location('12345'));
        $delivery->setShippingCosts(new CalculatedPrice(2.5, 2.5, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $this->assertSame(1.0, $this->validate($delivery, 14.0)?->getParameters()['missingAmount']);
    }

    public function testMinimumIsReachedExactlyDespiteFloatSums(): void
    {
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]], 0.3)];

        $this->assertNull($this->validate($this->delivery($this->location('12345')), 0.1 + 0.2));
        $this->assertNull($this->validate($this->delivery($this->location('12345')), 0.7 - 0.4));
    }

    public function testNetPricesAreComparedGross(): void
    {
        // 14.02 net + 0.98 tax = 15.00 gross
        $context = $this->context(CartPrice::TAX_STATE_NET);

        $this->assertNull($this->validate($this->delivery($this->location('12345')), 14.02, $context, 0.98));
        $this->assertSame(0.98, $this->validate($this->delivery($this->location('12345')), 14.02, $context, 0.0)?->getParameters()['missingAmount']);
    }

    public function testTaxFreePricesAreComparedGross(): void
    {
        // 18.69 net = 20.00 gross at 7 %, half of it a dish with extras, 10 % discount without a tax rule of its own
        $dish = $this->taxFreeItem('dish', 9.345);
        $container = new LineItem('container', 'container')->setPrice(new CalculatedPrice(9.345, 9.345, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $container->setChildren(new LineItemCollection([$this->taxFreeItem('base', 8.0), $this->taxFreeItem('extra', 1.345)]));
        $discount = new LineItem('discount', LineItem::PROMOTION_LINE_ITEM_TYPE)->setPrice(new CalculatedPrice(-1.869, -1.869, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $delivery = $this->delivery($this->location('12345'));
        $context = $this->context(CartPrice::TAX_STATE_FREE);
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]], 18.0)];

        $this->assertNull($this->validate($delivery, 16.821, $context, items: [$dish, $container, $discount]));

        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]], 19.0)];
        $parameters = $this->validate($delivery, 16.821, $context, items: [$dish, $container, $discount])?->getParameters();
        $this->assertSame([18.0, 1.0], [$parameters['goodsValue'] ?? null, $parameters['missingAmount'] ?? null]);
    }

    private function taxFreeItem(string $id, float $net): LineItem
    {
        return new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE)
            ->setPayloadValue('taxId', '7.0')
            ->setPrice(new CalculatedPrice($net, $net, new CalculatedTaxCollection(), new TaxRuleCollection()));
    }

    public function testMinimumIsConvertedToTheCurrencyOfTheContext(): void
    {
        $this->assertSame(30.0, $this->validate($this->delivery($this->location('12345')), 20.0, $this->context(currencyFactor: 2.0))?->getParameters()['minimumOrderValue']);
    }

    public function testNothingIsBlockedWhereAreasDoNotApply(): void
    {
        $this->assertNull($this->validate($this->delivery($this->location('12345')), 15.0));
        $this->assertNull($this->validate($this->delivery($this->location('99999'), 'pickup'), 1.0));
        $this->assertNull($this->validate($this->delivery($this->locationWithoutAddress()), 1.0));
        $this->assertNull($this->validate(null, 1.0));
        $this->assertNull($this->validate($this->delivery($this->location('99999')), 1.0, $this->context(source: new AdminApiSource('user'))));
        $this->assertNull($this->validate($this->delivery($this->location('99999')), 1.0, $this->context(adminOrder: true)));

        $this->enabled = false;
        $this->assertNull($this->validate($this->delivery($this->location('99999')), 1.0));

        $this->enabled = true;
        $this->areas = [];
        $this->assertNull($this->validate($this->delivery($this->location('99999')), 1.0));
    }

    /**
     * @param list<LineItem>|null $items
     */
    private function validate(?Delivery $delivery, float $goods, ?SalesChannelContext $context = null, float $tax = 0.0, ?array $items = null): ?Error
    {
        $context ??= $this->context();
        $price = new CalculatedPrice($goods, $goods, new CalculatedTaxCollection([new CalculatedTax($tax, 7.0, $goods)]), new TaxRuleCollection());
        $cart = new Cart('token');
        $cart->setLineItems(new LineItemCollection($items ?? [new LineItem('item', LineItem::PRODUCT_LINE_ITEM_TYPE)->setPrice($price)]));
        $cart->setDeliveries(new DeliveryCollection($delivery === null ? [] : [$delivery]));
        $cart->setPrice(new CartPrice($goods, $goods, $goods, new CalculatedTaxCollection(), new TaxRuleCollection(), $context->getTaxState()));

        $errors = new ErrorCollection();
        new DeliveryAreaValidator($this->deliveryAreas())->validate($cart, $errors, $context);
        $this->assertLessThan(2, $errors->count());

        return $errors->first();
    }
}
