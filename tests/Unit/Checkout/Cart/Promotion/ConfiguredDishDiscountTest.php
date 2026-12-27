<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Promotion;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\Promotion\DishCartScopeDiscountPackager;
use ShopBite\Checkout\Cart\Promotion\DishPackageRules;
use ShopBite\Checkout\Cart\Promotion\DishPromotionProcessor;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartProcessorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Rule\GoodsPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemInCategoryRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemListPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemOfTypeRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemPropertyRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemTagRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemTotalPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemUnitPriceRule;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Promotion\Cart\PromotionCollector;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Framework\Rule\Rule;

/**
 * Discounts with Shopware's real promotion services: every case runs on the services as Shopware
 * delivers them ("today") and with the decorators of this plugin ("wanted").
 */
#[CoversClass(DishCartScopeDiscountPackager::class)]
#[CoversClass(DishPackageRules::class)]
#[CoversClass(DishPromotionProcessor::class)]
class ConfiguredDishDiscountTest extends TestCase
{
    use PromotionServices;

    private const string PIZZA = '0190a1b2c3d4e5f60718293a4b5c6d01';
    private const string DRINKS = '0190a1b2c3d4e5f60718293a4b5c6d02';
    private const string EXTRAS = '0190a1b2c3d4e5f60718293a4b5c6d03';

    /**
     * Cart of every case: 2 pizzas 7.00 with an extra 1.50 (17.00), one plain pizza 7.00, one
     * cola 2.50.
     *
     * @return iterable<string, array{string, float, Rule|null, string, float, float}>
     */
    public static function discounts(): iterable
    {
        $pizzas = new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::PIZZA]);
        $extras = new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::EXTRAS]);

        // type, value, restriction, usage, today, wanted
        yield '10 %' => ['percentage', 10, null, 'none', -0.95, -2.65];
        yield '100 %' => ['percentage', 100, null, 'none', -9.5, -26.5];
        yield '5.00' => ['absolute', 5, null, 'none', -5, -5];
        yield '12.00' => ['absolute', 12, null, 'none', -9.5, -12];
        yield '100.00' => ['absolute', 100, null, 'none', -9.5, -26.5];
        yield '10 % on pizzas' => ['percentage', 10, $pizzas, 'all', -0.7, -2.4];
        yield '100.00 on pizzas' => ['absolute', 100, $pizzas, 'all', -7, -24];
        yield '10 % on extras' => ['percentage', 10, $extras, 'all', 0, 0];
        yield 'cheapest item free' => ['percentage', 100, null, 'cheapest', -2.5, -2.5];
        yield 'cheapest pizza free' => ['percentage', 100, $pizzas, 'cheapest', -7, -7];
        yield 'half price on the dearest item' => ['percentage', 50, null, 'dearest', -3.5, -4.25];
        yield '20.00 off the dearest item' => ['absolute', 20, null, 'dearest', -7, -8.5];
        // left out as before, see DishCartScopeDiscountPackager
        yield 'all items for 5.00' => ['fixed', 5, null, 'none', -4.5, -4.5];
        yield 'every pizza for 5.00' => ['fixed_unit', 5, $pizzas, 'all', -2, -2];
    }

    #[DataProvider('discounts')]
    public function testDiscountCountsConfiguredDishes(string $type, float $value, ?Rule $restriction, string $usage, float $today, float $wanted): void
    {
        $filter = match ($usage) {
            'cheapest' => self::FILTER_CHEAPEST,
            'dearest' => self::FILTER_DEAREST,
            default => [],
        };
        $discount = fn (): LineItem => $this->discount($type, $value, $restriction, $filter);
        $items = fn (): array => [$this->pizzas(), $this->plain('plain', 7, payload: ['categoryIds' => [self::PIZZA]]), $this->cola()];

        $this->assertSame($today, $this->discountOf($this->calculate(false, $items(), [$discount()])), 'Shopware as delivered');

        $cart = $this->calculate(true, $items(), [$discount()]);
        $this->assertSame($wanted, $this->discountOf($cart));
        $this->assertSame(round(26.5 + $wanted, 2), $cart->getPrice()->getTotalPrice());
    }

    public function testDiscountOfTheTicket(): void
    {
        $items = fn (): array => [$this->pizzas(), $this->cola()];

        $this->assertSame(-0.25, $this->discountOf($this->calculate(false, $items(), [$this->discount('percentage', 10)])));
        $this->assertSame(-1.95, $this->discountOf($this->calculate(true, $items(), [$this->discount('percentage', 10)])));
        $this->assertSame(-2.5, $this->discountOf($this->calculate(false, $items(), [$this->discount('percentage', 100)])));

        $cart = $this->calculate(true, $items(), [$this->discount('percentage', 100)]);
        $this->assertSame(-19.5, $this->discountOf($cart));
        $this->assertSame(0.0, $cart->getPrice()->getTotalPrice());

        // The same cart with every child as a position of its own: Shopware rounds the tax of each
        // position, the discount takes back the tax of the sum. The cent that may remain is Shopware's.
        $plain = $this->calculate(false, [$this->plain('pizza', 7, 2), $this->plain('salami', 1.5, 2), $this->cola()], [$this->discount('percentage', 100)]);
        $this->assertSame($this->taxesOf($plain), $this->taxesOf($cart));
        $this->assertSame($plain->getPrice()->getCalculatedTaxes()->getAmount(), $cart->getPrice()->getCalculatedTaxes()->getAmount());
        $this->assertEqualsWithDelta(0.0, $cart->getPrice()->getCalculatedTaxes()->getAmount(), 0.0101);
    }

    public function testCartWithConfiguredDishesOnly(): void
    {
        $this->assertSame(0.0, $this->discountOf($this->calculate(false, [$this->pizzas()], [$this->discount('percentage', 10)])));
        $this->assertSame(-1.7, $this->discountOf($this->calculate(true, [$this->pizzas()], [$this->discount('percentage', 10)])));
    }

    public function testCompositionNamesTheDishWithItsQuantityAndNoChild(): void
    {
        $cart = $this->calculate(true, [$this->pizzas(), $this->cola()], [$this->discount('percentage', 10)]);

        $this->assertEqualsWithDelta(
            [
                ['id' => 'cola', 'quantity' => 1, 'discount' => 0.25],
                ['id' => 'pizzas', 'quantity' => 2, 'discount' => 1.7],
            ],
            $cart->get('voucher')?->getPayloadValue('composition'),
            0.0001,
        );
    }

    /**
     * @return iterable<string, array{Rule, bool}>
     */
    public static function restrictions(): iterable
    {
        $pizza = md5('pizza');
        $salami = md5('salami');

        yield 'product: the dish' => [new LineItemRule(Rule::OPERATOR_EQ, [$pizza]), true];
        yield 'product: the extra' => [new LineItemRule(Rule::OPERATOR_EQ, [$salami]), false];
        // Shopware compares product and parent, so "is not" has to name both, for a plain dish too.
        yield 'product: all but the dish' => [new LineItemRule(Rule::OPERATOR_NEQ, [$pizza, md5('parent')]), false];
        yield 'product: all but the extra' => [new LineItemRule(Rule::OPERATOR_NEQ, [$salami]), true];
        yield 'product: the dish by its parent' => [new LineItemRule(Rule::OPERATOR_EQ, [md5('parent')]), true];
        yield 'category of the dish' => [new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::PIZZA]), true];
        yield 'category of the extra' => [new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::EXTRAS]), false];
        yield 'category of another dish' => [new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::DRINKS]), false];
        yield 'all but the category of the dish' => [new LineItemInCategoryRule(Rule::OPERATOR_NEQ, [self::PIZZA]), false];
        yield 'tag of the dish' => [new LineItemTagRule(Rule::OPERATOR_EQ, ['lunch']), true];
        yield 'tag of the extra' => [new LineItemTagRule(Rule::OPERATOR_EQ, ['topping']), false];
        yield 'property of the dish' => [new LineItemPropertyRule(['vegetarian']), true];
        yield 'option of the dish' => [new LineItemPropertyRule(['large']), true];
        yield 'property of the extra' => [new LineItemPropertyRule(['pork']), false];
        yield 'type: product' => [new LineItemOfTypeRule(Rule::OPERATOR_EQ, LineItem::PRODUCT_LINE_ITEM_TYPE), true];
        yield 'type: all but products' => [new LineItemOfTypeRule(Rule::OPERATOR_NEQ, LineItem::PRODUCT_LINE_ITEM_TYPE), false];
        yield 'type: container' => [new LineItemOfTypeRule(Rule::OPERATOR_EQ, LineItem::CONTAINER_LINE_ITEM), false];
        // Conditions on the price see the price of the position, the one the guest sees.
        yield 'price from 8.50' => [new LineItemUnitPriceRule(Rule::OPERATOR_GTE, 8.5), true];
        yield 'price from 9.00' => [new LineItemUnitPriceRule(Rule::OPERATOR_GTE, 9.0), false];
        yield 'reduced from 9.00' => [new LineItemListPriceRule(Rule::OPERATOR_EQ, 9.0), true];
    }

    #[DataProvider('restrictions')]
    public function testRestrictionMatchesTheDishNeverAnExtra(Rule $restriction, bool $matches): void
    {
        $cart = $this->calculate(true, [$this->pizzas()], [$this->discount('percentage', 10, $restriction)]);

        $this->assertSame($matches ? -1.7 : 0.0, $this->discountOf($cart));
    }

    public function testPriceRulesSeeOneUnitLikeForAPlainDish(): void
    {
        // Shopware checks a restriction twice, on the position and on one unit of it.
        $restriction = new LineItemTotalPriceRule(Rule::OPERATOR_GTE, 10.0);
        $discount = fn (): LineItem => $this->discount('percentage', 10, $restriction);

        $this->assertSame(0.0, $this->discountOf($this->calculate(true, [$this->plain('plain', 7, 2)], [$discount()])));
        $this->assertSame(0.0, $this->discountOf($this->calculate(true, [$this->pizzas()], [$discount()])));
    }

    /**
     * @return iterable<string, array{string, int, bool}>
     */
    public static function mixedTaxes(): iterable
    {
        foreach ([CartPrice::TAX_STATE_GROSS, CartPrice::TAX_STATE_NET] as $taxState) {
            foreach ([1, 2, 3, 7] as $quantity) {
                yield sprintf('%s, quantity %d', $taxState, $quantity) => [$taxState, $quantity, false];
                yield sprintf('%s, quantity %d, restricted', $taxState, $quantity) => [$taxState, $quantity, true];
            }
        }
    }

    #[DataProvider('mixedTaxes')]
    public function testTaxOfADishWithTwoTaxRatesIsInProportion(string $taxState, int $quantity, bool $restricted): void
    {
        // 9.99 at 7 % and a bottle 3.33 at 19 %: a full discount takes back exactly these taxes.
        $menu = $this->configured('menu', $quantity, $this->plain('pizza', 9.99, $quantity, 7, ['categoryIds' => [self::PIZZA]]), $this->plain('bottle', 3.33, $quantity, 19));
        $restriction = $restricted ? new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::PIZZA]) : null;
        $cart = $this->calculate(true, [$menu], [$this->discount('percentage', 100, $restriction)], $this->context($taxState));

        $this->assertSame(-round(13.32 * $quantity, 2), $this->discountOf($cart));
        $taxes = $this->taxesOf($cart);
        $this->assertSame(['7', '19'], array_map(strval(...), array_keys($taxes)));
        foreach (['7' => 9.99, '19' => 3.33] as $rate => $price) {
            $this->assertEqualsWithDelta(-$price * $quantity, $taxes[$rate][1], 0.0101);
            $tax = $menu->getPrice()?->getCalculatedTaxes()->get((string) $rate)?->getTax() ?? 0.0;
            $this->assertEqualsWithDelta(-$tax, $taxes[$rate][0], 0.0051 * $quantity);
        }
        $this->assertEqualsWithDelta(0.0, $cart->getPrice()->getTotalPrice(), 0.0001);
    }

    public function testTwoPromotionsBehaveAsForPlainDishes(): void
    {
        $discounts = fn (): array => [
            $this->discount('percentage', 80, id: 'first', payload: ['priority' => 2]),
            $this->discount('absolute', 5, id: 'second'),
        ];
        $plain = $this->calculate(true, [$this->plain('pizzas', 8.5, 2), $this->cola()], $discounts());
        $configured = $this->calculate(true, [$this->pizzas(), $this->cola()], $discounts());

        $this->assertSame([-15.6, -3.9], [$this->discountOf($configured, 'first'), $this->discountOf($configured, 'second')]);
        $this->assertSame($this->discountOf($plain, 'first'), $this->discountOf($configured, 'first'));
        $this->assertSame($this->discountOf($plain, 'second'), $this->discountOf($configured, 'second'));
        $this->assertSame(0.0, $configured->getPrice()->getTotalPrice());
    }

    public function testMaximumOfAPercentageHolds(): void
    {
        $cart = $this->calculate(true, [$this->pizzas(), $this->cola()], [$this->discount('percentage', 50, payload: ['maxValue' => '4'])]);

        $this->assertSame(-4.0, $this->discountOf($cart));
    }

    public function testCartKeepsItsPositionsAndTheirPrices(): void
    {
        $items = fn (): array => [$this->pizzas(), $this->cola()];
        $without = $this->calculate(true, $items(), []);
        $with = $this->calculate(true, $items(), [$this->discount('percentage', 10, new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::PIZZA]))]);
        $this->assertSame(['cola', 'voucher', 'pizzas'], array_keys($with->getLineItems()->getElements()));
        $with->getLineItems()->remove('voucher');

        $json = static fn (Cart $cart): string => (string) preg_replace('/"uniqueIdentifier":"[0-9a-f]+"/', '', json_encode($cart->getLineItems(), \JSON_THROW_ON_ERROR));
        $this->assertSame($json($without), $json($with));
    }

    /**
     * @return iterable<string, array{Rule, bool, bool}>
     */
    public static function requirements(): iterable
    {
        // The cart holds 17.00 in configured pizzas and 2.50 for a cola.
        yield 'goods from 19.50' => [new GoodsPriceRule(Rule::OPERATOR_GTE, 19.5), false, true];
        yield 'goods from 19.51, extras do not count twice' => [new GoodsPriceRule(Rule::OPERATOR_GTE, 19.51), false, false];
        yield 'a pizza in the cart' => [new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::PIZZA]), false, true];
        yield 'an extra in the cart' => [new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::EXTRAS]), false, false];
    }

    #[DataProvider('requirements')]
    public function testConditionsOfAPromotionSeeConfiguredDishesOnce(Rule $requirement, bool $today, bool $wanted): void
    {
        foreach ([$today, $wanted] as $decorated => $granted) {
            $cart = $this->calculate((bool) $decorated, [$this->pizzas(), $this->cola()], [$this->discount('absolute', 1, requirement: $requirement)]);
            $this->assertSame($granted ? -1.0 : 0.0, $this->discountOf($cart));
        }
    }

    public function testValueOfTheGoodsForDeliveryRulesDoesNotChange(): void
    {
        // Minimum order values and free delivery limits are rules on the goods; a discount is none.
        $goods = static fn (Cart $cart): float => new LineItemCollection($cart->getLineItems()->filterGoodsFlat())->getPrices()->getTotalPriceAmount();
        $without = $this->calculate(false, [$this->pizzas(), $this->cola()], []);
        $with = $this->calculate(true, [$this->pizzas(), $this->cola()], [$this->discount('percentage', 50)]);

        $this->assertSame(-9.75, $this->discountOf($with));
        $this->assertSame($goods($without), $goods($with));
    }

    /**
     * @return iterable<string, array{CartDataCollection, CartBehavior}>
     */
    public static function nothingToCalculate(): iterable
    {
        yield 'no promotion' => [new CartDataCollection(), new CartBehavior()];
        yield 'promotions are skipped' => [
            new CartDataCollection([PromotionProcessor::DATA_KEY => new LineItemCollection()]),
            new CartBehavior([PromotionProcessor::SKIP_PROMOTION => true]),
        ];
    }

    #[DataProvider('nothingToCalculate')]
    public function testCartWithoutAPromotionToCalculateIsLeftToShopware(CartDataCollection $data, CartBehavior $behavior): void
    {
        $inner = $this->createMock(CartProcessorInterface::class);
        $inner->expects($this->once())->method('process');
        $original = new Cart('test');
        $original->setLineItems(new LineItemCollection([$this->pizzas()]));
        $cart = new Cart('test');

        new DishPromotionProcessor($inner, $this->containers(), $this->amounts(), new PercentageTaxRuleBuilder())
            ->process($data, $original, $cart, $this->context(), $behavior);

        $this->assertNull($original->get('pizzas')?->getPrice(), 'not priced before its turn');
        $this->assertCount(0, $cart->getLineItems());
    }

    public function testFailureOfThePromotionsLeavesNoStandInBehind(): void
    {
        $inner = $this->createStub(CartProcessorInterface::class);
        $inner->method('process')->willThrowException(new \RuntimeException('another plugin'));
        $data = new CartDataCollection([PromotionProcessor::DATA_KEY => new LineItemCollection([$this->discount('percentage', 10)])]);
        $original = new Cart('test');
        $original->setLineItems(new LineItemCollection([$this->pizzas()]));
        $cart = new Cart('test');

        try {
            new DishPromotionProcessor($inner, $this->containers(), $this->amounts(), new PercentageTaxRuleBuilder())
                ->process($data, $original, $cart, $this->context(), new CartBehavior());
            $this->fail('the failure is not hidden');
        } catch (\RuntimeException $exception) {
            $this->assertSame('another plugin', $exception->getMessage());
        }
        $this->assertCount(0, $cart->getLineItems());

        // A decorator around the promotions that catches the failure: Shopware goes on with the containers.
        $this->containers()->process($data, $original, $cart, $this->context(), new CartBehavior());
        $this->assertSame(2, $cart->get('pizzas')?->getQuantity());
        $this->assertSame(17.0, $cart->get('pizzas')->getPrice()?->getTotalPrice());
        $this->assertCount(2, $cart->get('pizzas')->getChildren());
    }

    public function testContainerProcessorMayBeDecorated(): void
    {
        $containers = $this->createMock(CartProcessorInterface::class);
        $containers->expects($this->once())->method('process')->willReturnCallback($this->containers()->process(...));
        $data = new CartDataCollection([PromotionProcessor::DATA_KEY => new LineItemCollection([$this->discount('percentage', 10)])]);
        $original = new Cart('test');
        $original->setLineItems(new LineItemCollection([$this->pizzas()]));
        $cart = new Cart('test');

        $this->promotions(true, $containers)->process($data, $original, $cart, $this->context(), new CartBehavior());

        $this->assertSame(-1.7, $this->discountOf($cart));
    }

    public function testDishIsNoProductForTheNextDiscount(): void
    {
        $cart = $this->calculate(true, [$this->pizzas(), $this->cola()], [
            $this->discount('percentage', 10, id: 'first', payload: ['priority' => 2]),
            $this->discount('percentage', 10, id: 'set', payload: [
                'discountScope' => 'set',
                'setGroups' => [['groupId' => 'group', 'packagerKey' => 'COUNT', 'value' => 2.0, 'sorterKey' => 'PRICE_ASC', 'rules' => new RuleCollection()]],
            ]),
        ]);

        $this->assertSame(-1.95, $this->discountOf($cart, 'first'));
        $this->assertSame(0.0, $this->discountOf($cart, 'set'));
    }

    public function testDishThatIsNoGoodDoesNotCountAsGoods(): void
    {
        $discount = fn (): LineItem => $this->discount('absolute', 1, requirement: new GoodsPriceRule(Rule::OPERATOR_GTE, 19.5));
        $dish = $this->pizzas();
        $dish->setGood(false);

        $this->assertSame(-1.0, $this->discountOf($this->calculate(true, [$this->pizzas(), $this->cola()], [$discount()])));
        $this->assertSame(0.0, $this->discountOf($this->calculate(true, [$dish, $this->cola()], [$discount()])));
    }

    public function testDishThatIsNotStackableIsLeftOutLikeAProduct(): void
    {
        $dish = $this->pizzas();
        $dish->setStackable(false);
        $plain = $this->plain('plain', 8.5, 2);
        $plain->setStackable(false);

        foreach ([$dish, $plain] as $item) {
            $this->assertSame(-0.25, $this->discountOf($this->calculate(true, [$item, $this->cola()], [$this->discount('percentage', 10)])));
        }
    }

    /**
     * @return iterable<string, array{0: int, 1: int, 2: int, 3: float, 4: float, 5?: float}>
     */
    public static function quantitiesOfTheirOwn(): iterable
    {
        // quantity of the dish, of the pizza 7.00, of the extra 1.50, price of the dish, 100 % of it, rounding
        yield 'fewer pizzas' => [2, 1, 2, 10.0, -10.0];
        yield 'fewer extras' => [2, 2, 1, 15.5, -15.5];
        yield 'more extras' => [1, 1, 2, 10.0, -10.0];
        yield 'not divisible, one unit rounded down' => [3, 2, 1, 15.5, -15.48];
        // 8.70 / 0.01 is 869.99... as a float
        yield 'divisible, no cent lost' => [5, 6, 1, 43.5, -43.5];
        // one unit is 3.33: 3.30, because 3 x 3.35 is more than the dish
        yield 'rounded to 0.05' => [3, 1, 2, 10.0, -9.9, 0.05];
    }

    #[DataProvider('quantitiesOfTheirOwn')]
    public function testDiscountNeverExceedsADishWhoseChildrenHaveOtherQuantities(int $quantity, int $pizzas, int $extras, float $price, float $wanted, float $interval = 0.01): void
    {
        // A safeguard: Shopware changes the quantity of a child alone for limited stock or a minimum
        // purchase, but refuses such a dish (HTTP 400) before promotions are calculated.
        foreach (['percentage', 'absolute'] as $type) {
            $dish = $this->pizzas($quantity);
            foreach (['pizza' => $pizzas, 'salami' => $extras] as $id => $own) {
                $child = $dish->getChildren()->get($id);
                $definition = $child?->getPriceDefinition();
                \assert($child !== null && $definition instanceof QuantityPriceDefinition);
                $child->setQuantity($own);
                $definition->setQuantity($own);
            }
            // the cola is dear enough that the value of the cart does not limit the discount
            $cart = $this->calculate(true, [$dish, $this->plain('cola', 50)], [$this->discount($type, 100, new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::PIZZA]))], $this->context(interval: $interval));

            $this->assertSame($price, $dish->getPrice()?->getTotalPrice());
            $this->assertSame($wanted, $this->discountOf($cart), $type);
        }
    }

    public function testOrderFromBeforeKeepsItsDiscountWhenRecalculated(): void
    {
        // The Administration recalculates the stored promotions of an order when it is edited.
        $behavior = new CartBehavior([PromotionCollector::PIN_MANUAL_PROMOTIONS => true, PromotionCollector::PIN_AUTOMATIC_PROMOTIONS => true]);
        $stored = fn (array $ids): LineItem => $this->discount('percentage', 10, payload: [
            'composition' => array_map(static fn (string $id): array => ['id' => $id, 'quantity' => 1, 'discount' => 0.25], $ids),
        ]);
        $items = fn (): array => [$this->pizzas(), $this->cola()];

        $this->assertSame(-0.25, $this->discountOf($this->calculate(true, $items(), [$stored(['cola'])], behavior: $behavior)));
        $this->assertSame(-1.95, $this->discountOf($this->calculate(true, $items(), [$stored(['pizzas', 'cola'])], behavior: $behavior)));
        // a promotion added to the order now
        $this->assertSame(-1.95, $this->discountOf($this->calculate(true, $items(), [$this->discount('percentage', 10)], behavior: $behavior)));
        // a cart, whatever its discount carries
        $this->assertSame(-1.95, $this->discountOf($this->calculate(true, $items(), [$stored(['cola'])])));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function setScopes(): iterable
    {
        yield 'set' => ['set'];
        yield 'set group' => ['setgroup'];
    }

    #[DataProvider('setScopes')]
    public function testSetsLeaveConfiguredDishesOutAsBefore(string $scope): void
    {
        $discount = fn (): LineItem => $this->discount('percentage', 10, payload: [
            'discountScope' => $scope,
            'groupId' => '1',
            'setGroups' => [['groupId' => 'group', 'packagerKey' => 'COUNT', 'value' => 2.0, 'sorterKey' => 'PRICE_ASC', 'rules' => new RuleCollection()]],
        ]);

        foreach ([false, true] as $decorated) {
            $cart = $this->calculate($decorated, [$this->pizzas(), $this->plain('plain', 7), $this->cola()], [$discount()]);
            $this->assertSame(-0.95, $this->discountOf($cart));
            $cart = $this->calculate($decorated, [$this->pizzas(), $this->cola()], [$discount()]);
            $this->assertSame(0.0, $this->discountOf($cart));
        }
    }

    public function testContainerWithoutItsDishIsLeftOut(): void
    {
        $container = $this->configured('foreign', 1, $this->plain('part', 9));
        $container->setReferencedId(null);

        $this->assertSame(-0.25, $this->discountOf($this->calculate(true, [$container, $this->cola()], [$this->discount('percentage', 10)])));
    }

    private function pizzas(int $quantity = 2): LineItem
    {
        $pizza = $this->plain('pizza', 7, $quantity, payload: [
            'categoryIds' => [self::PIZZA],
            'tagIds' => ['lunch'],
            'propertyIds' => ['vegetarian'],
            'optionIds' => ['large'],
            'parentId' => md5('parent'),
        ]);
        $definition = $pizza->getPriceDefinition();
        \assert($definition instanceof QuantityPriceDefinition);
        $definition->setListPrice(9.0);

        return $this->configured(
            'pizzas',
            $quantity,
            $pizza,
            $this->plain('salami', 1.5, $quantity, payload: ['categoryIds' => [self::EXTRAS], 'tagIds' => ['topping'], 'propertyIds' => ['pork']]),
        );
    }

    private function cola(int $quantity = 1): LineItem
    {
        return $this->plain('cola', 2.5, $quantity, 19, ['categoryIds' => [self::DRINKS]]);
    }
}
