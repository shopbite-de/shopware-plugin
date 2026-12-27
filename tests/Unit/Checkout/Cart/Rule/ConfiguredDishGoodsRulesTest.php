<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Rule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\Dish\DishStandIn;
use ShopBite\Checkout\Cart\Rule\DishGoodsRule;
use ShopBite\Checkout\Cart\Rule\DishGoodsRuleSubscriber;
use ShopBite\Tests\Unit\Checkout\Cart\Promotion\PromotionServices;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryInformation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Rule\CartPositionPriceRule;
use Shopware\Core\Checkout\Cart\Rule\CartRuleScope;
use Shopware\Core\Checkout\Cart\Rule\CartWeightRule;
use Shopware\Core\Checkout\Cart\Rule\GoodsCountRule;
use Shopware\Core\Checkout\Cart\Rule\GoodsPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemGoodsTotalRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemInCategoryRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemOfManufacturerRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemOfTypeRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemPropertyRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemScope;
use Shopware\Core\Checkout\Cart\Rule\LineItemTagRule;
use Shopware\Core\Content\Rule\RuleDefinition;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\Rule\Container\AndRule;
use Shopware\Core\Framework\Rule\Container\FilterRule;
use Shopware\Core\Framework\Rule\Container\NotRule;
use Shopware\Core\Framework\Rule\Container\OrRule;
use Shopware\Core\Framework\Rule\Rule;

/**
 * Shopware's conditions about the goods on carts that its real processors calculated: "today" is
 * the condition as Shopware delivers it, "wanted" the same condition after this plugin loaded it.
 */
#[CoversClass(DishStandIn::class)]
#[CoversClass(DishGoodsRule::class)]
#[CoversClass(DishGoodsRuleSubscriber::class)]
class ConfiguredDishGoodsRulesTest extends TestCase
{
    use PromotionServices;

    private const string PIZZA = '0190a1b2c3d4e5f60718293a4b5c6d01';
    private const string DRINKS = '0190a1b2c3d4e5f60718293a4b5c6d02';
    private const string EXTRAS = '0190a1b2c3d4e5f60718293a4b5c6d03';

    /**
     * @return iterable<string, array{string, string, Rule|null, float, float}> condition, cart, filter, today, wanted
     */
    public static function goods(): iterable
    {
        $pizzas = new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::PIZZA]);
        $extras = new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::EXTRAS]);
        $noDrinks = new LineItemInCategoryRule(Rule::OPERATOR_NEQ, [self::DRINKS]);
        $products = new LineItemOfTypeRule(Rule::OPERATOR_EQ, LineItem::PRODUCT_LINE_ITEM_TYPE);

        yield 'price: plain dishes' => ['price', 'plain', null, 9.5, 9.5];
        yield 'price: configured dish without extras' => ['price', 'without extras', null, 14, 7];
        yield 'price: configured dish with extras' => ['price', 'with extras', null, 17, 8.5];
        yield 'price: quantity 2' => ['price', 'quantity 2', null, 34, 17];
        yield 'price: mixed' => ['price', 'mixed', null, 43.5, 26.5];
        yield 'price: mixed, with a voucher' => ['price', 'voucher', null, 43.5, 26.5];
        yield 'price: mixed, only pizzas' => ['price', 'mixed', $pizzas, 21, 24];
        yield 'price: mixed, all but drinks' => ['price', 'mixed', $noDrinks, 41, 24];
        yield 'price: mixed, only products' => ['price', 'mixed', $products, 26.5, 26.5];
        // An extra is no item of its own, as for vouchers.
        yield 'price: mixed, only extras' => ['price', 'mixed', $extras, 3, 0];

        yield 'count: plain dishes' => ['count', 'plain', null, 2, 2];
        yield 'count: configured dish without extras' => ['count', 'without extras', null, 2, 1];
        yield 'count: configured dish with extras' => ['count', 'with extras', null, 3, 1];
        yield 'count: quantity 2' => ['count', 'quantity 2', null, 3, 1];
        yield 'count: mixed' => ['count', 'mixed', null, 5, 3];
        yield 'count: mixed, with a voucher' => ['count', 'voucher', null, 5, 3];
        yield 'count: mixed, only pizzas' => ['count', 'mixed', $pizzas, 2, 2];

        yield 'quantity: plain dishes' => ['quantity', 'plain', null, 2, 2];
        yield 'quantity: configured dish without extras' => ['quantity', 'without extras', null, 2, 1];
        yield 'quantity: configured dish with extras' => ['quantity', 'with extras', null, 3, 1];
        yield 'quantity: quantity 2' => ['quantity', 'quantity 2', null, 6, 2];
        yield 'quantity: mixed' => ['quantity', 'mixed', null, 8, 4];
        yield 'quantity: mixed, with a voucher' => ['quantity', 'voucher', null, 8, 4];
        yield 'quantity: mixed, only pizzas' => ['quantity', 'mixed', $pizzas, 3, 3];
    }

    #[DataProvider('goods')]
    public function testConfiguredDishCountsOnce(string $condition, string $cart, ?Rule $filter, float $today, float $wanted): void
    {
        $scope = new CartRuleScope($this->cart($cart), $this->context());

        $this->assertValue($today, static fn (string $operator, float $value): Rule => self::condition($condition, $operator, $value, $filter), $scope);
        $this->assertValue($wanted, fn (string $operator, float $value): Rule => $this->loaded(self::condition($condition, $operator, $value, $filter)), $scope);
    }

    public function testOtherSumsAreRightAsShopwareDeliversThem(): void
    {
        // "Position price" is the value of the goods after vouchers, weights come from the parts only.
        foreach (['plain' => [9.5, 0.7], 'with extras' => [8.5, 0.6], 'quantity 2' => [17, 1.2], 'mixed' => [26.5, 1.9], 'voucher' => [24.5, 1.9]] as $cart => [$price, $weight]) {
            $scope = new CartRuleScope($this->cart($cart), $this->context());
            $this->assertValue($price, static fn (string $operator, float $value): Rule => new CartPositionPriceRule($operator, $value), $scope);
            $this->assertValue($weight, static fn (string $operator, float $value): Rule => new CartWeightRule($operator, $value), $scope);
        }
    }

    public function testMinimumOrderValueOfTheTicket(): void
    {
        $scope = new CartRuleScope($this->calculate(true, [$this->pizzas(2), $this->cola()], []), $this->context());
        $minimum = static fn (): Rule => new AndRule([new OrRule([new AndRule([new GoodsPriceRule(Rule::OPERATOR_GTE, 30.0)])])]);
        $below = static fn (): Rule => new AndRule([new NotRule([new GoodsPriceRule(Rule::OPERATOR_GTE, 30.0)])]);

        $this->assertTrue($minimum()->match($scope), 'today');
        $this->assertFalse($this->loaded($minimum())->match($scope));
        $this->assertFalse($below()->match($scope), 'today');
        $this->assertTrue($this->loaded($below())->match($scope));
    }

    public function testTwoDishesWithTheSameExtra(): void
    {
        // Extras have the id of their product, and parts of a dish are not stackable: Shopware
        // merges the two extras and throws, so the guest got no cart at all.
        $dishes = [];
        foreach (['margherita', 'funghi'] as $id) {
            $dishes[] = $this->configured($id, 1, $this->plain($id . '-main', 7), $this->plain('salami', 1.5));
        }
        foreach ($dishes as $dish) {
            foreach ($dish->getChildren() as $part) {
                $part->setStackable(false);
            }
        }
        $scope = new CartRuleScope($this->calculate(true, $dishes, []), $this->context());

        foreach (['price' => 17, 'count' => 2, 'quantity' => 2] as $condition => $value) {
            $this->assertValue($value, fn (string $operator, float $value): Rule => $this->loaded(self::condition($condition, $operator, $value, null)), $scope);
            try {
                self::condition($condition, Rule::OPERATOR_GTE, 1, null)->match($scope);
                $this->fail('Shopware does not throw any more');
            } catch (CartException $exception) {
                $this->assertSame(CartException::CART_LINE_ITEM_NOT_STACKABLE_CODE, $exception->getErrorCode());
            }
        }
    }

    public function testItemWithTheIdOfAPartKeepsItsQuantity(): void
    {
        // The extra as a position of its own: both have the id of the product. Shopware adds the
        // quantity of the extra to the position in the cart, each time a condition is compared.
        $cart = $this->calculate(true, [$this->plain('salami', 1.5), $this->pizzas(2)], []);
        $scope = new CartRuleScope($cart, $this->context());

        foreach (['price' => 18.5, 'count' => 2, 'quantity' => 3] as $condition => $value) {
            $this->assertValue($value, fn (string $operator, float $value): Rule => $this->loaded(self::condition($condition, $operator, $value, null)), $scope);
        }
        $this->assertSame([1, 2], [$cart->get('salami')?->getQuantity(), $cart->get('pizzas')?->getQuantity()]);
        $this->assertSame(2, $cart->get('pizzas')?->getChildren()->get('salami')?->getQuantity());
        $this->assertSame(1.5, $cart->get('salami')?->getPrice()?->getTotalPrice());

        new GoodsPriceRule(Rule::OPERATOR_GTE, 1.0)->match($scope);
        $this->assertSame(3, $cart->get('salami')->getQuantity(), 'today');
    }

    public function testPositionsWithEqualIdsAreNotMerged(): void
    {
        // A cart merges equal ids when they are added, but an id can be changed later.
        $cart = $this->calculate(true, [$this->plain('salami', 1.5), $this->pizzas(2)], []);
        $cart->get('pizzas')?->setId('salami');
        $scope = new CartRuleScope($cart, $this->context());

        foreach (['price' => 18.5, 'count' => 2, 'quantity' => 3] as $condition => $value) {
            $this->assertValue($value, fn (string $operator, float $value): Rule => $this->loaded(self::condition($condition, $operator, $value, null)), $scope);
        }
        $this->assertSame([1, 2], array_values($cart->getLineItems()->map(static fn (LineItem $item): int => $item->getQuantity())));
    }

    public function testMatchingLeavesTheCartAsItIs(): void
    {
        $cart = $this->cart('mixed');
        $before = serialize($cart);
        foreach (['price', 'count', 'quantity'] as $condition) {
            $this->loaded(self::condition($condition, Rule::OPERATOR_GTE, 1, new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::PIZZA])))
                ->match(new CartRuleScope($cart, $this->context()));
        }

        $this->assertSame($before, serialize($cart));
    }

    public function testDishWithoutItsProductStillCountsOnceWithItsPrice(): void
    {
        // Orders from before the dish carried the id of its product, in a flow.
        $dish = $this->pizzas(2);
        $dish->setReferencedId(null);
        $scope = new CartRuleScope($this->calculate(true, [$dish, $this->cola()], []), $this->context());

        $this->assertValue(19.5, fn (string $operator, float $value): Rule => $this->loaded(new GoodsPriceRule($operator, $value)), $scope);
        $this->assertValue(3, fn (string $operator, float $value): Rule => $this->loaded(new LineItemGoodsTotalRule($operator, (int) $value)), $scope);
    }

    public function testDishWhosePartsHaveAnotherQuantity(): void
    {
        // Edited orders keep the quantities they are given.
        $dish = $this->pizzas(2);
        $dish->getChildren()->get('pizza')?->setQuantity(4)->setPriceDefinition($this->plain('pizza', 7, 4)->getPriceDefinition());
        $scope = new CartRuleScope($this->calculate(true, [$dish], []), $this->context());

        $this->assertValue(31, fn (string $operator, float $value): Rule => $this->loaded(new GoodsPriceRule($operator, $value)), $scope);
        $this->assertValue(2, fn (string $operator, float $value): Rule => $this->loaded(new LineItemGoodsTotalRule($operator, (int) $value)), $scope);
    }

    /**
     * @return iterable<string, array{Rule}>
     */
    public static function conditionsAboutADish(): iterable
    {
        yield 'product: the dish' => [new LineItemRule(Rule::OPERATOR_EQ, [md5('pizza')])];
        yield 'product: the extra' => [new LineItemRule(Rule::OPERATOR_EQ, [md5('salami')])];
        yield 'category of the dish' => [new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::PIZZA])];
        yield 'category of the extra' => [new LineItemInCategoryRule(Rule::OPERATOR_EQ, [self::EXTRAS])];
        yield 'property of the dish' => [new LineItemPropertyRule(['vegetarian'])];
        yield 'property of the extra' => [new LineItemPropertyRule(['pork'])];
        yield 'manufacturer of the dish' => [new LineItemOfManufacturerRule(Rule::OPERATOR_EQ, ['kitchen'])];
        yield 'manufacturer of the extra' => [new LineItemOfManufacturerRule(Rule::OPERATOR_EQ, ['butcher'])];
        yield 'tag of the dish' => [new LineItemTagRule(Rule::OPERATOR_EQ, ['lunch'])];
        yield 'tag of the extra' => [new LineItemTagRule(Rule::OPERATOR_EQ, ['topping'])];
    }

    #[DataProvider('conditionsAboutADish')]
    public function testConditionsAboutADishAndItsExtrasStayShopwares(Rule $condition): void
    {
        $loaded = $this->loaded(new AndRule([$condition]));

        $this->assertInstanceOf(AndRule::class, $loaded);
        $this->assertSame([$condition], $loaded->getRules());
        $this->assertTrue($loaded->match(new CartRuleScope($this->cart('with extras'), $this->context())));
        $this->assertFalse($loaded->match(new CartRuleScope($this->calculate(true, [$this->cola()], []), $this->context())));
    }

    public function testConditionOnOneItemStaysShopwares(): void
    {
        // Restrictions of a voucher look at one item, which is the dish with its full price already.
        $dish = $this->calculate(true, [$this->plain('pizza', 7)], [])->get('pizza');
        \assert($dish !== null);
        $scope = new LineItemScope($dish, $this->context());

        $this->assertValue(7, fn (string $operator, float $value): Rule => $this->loaded(new GoodsPriceRule($operator, $value)), $scope);
        $this->assertValue(1, fn (string $operator, float $value): Rule => $this->loaded(new GoodsCountRule($operator, (int) $value)), $scope);
        $this->assertValue(1, fn (string $operator, float $value): Rule => $this->loaded(new LineItemGoodsTotalRule($operator, (int) $value)), $scope);
    }

    public function testRuleThatWasNotReadableIsLeftAlone(): void
    {
        $rule = new RuleEntity();
        $rule->setId('rule');
        $rule->setPayload(null);
        new DishGoodsRuleSubscriber()->wrap(new EntityLoadedEvent(new RuleDefinition(), [$rule], Context::createDefaultContext()));

        $this->assertNull($rule->getPayload());
    }

    /**
     * The condition as the cart gets it: the plugin sees it once Shopware has loaded the rule.
     */
    private function loaded(Rule $condition): Rule
    {
        $rule = new RuleEntity();
        $rule->setId('rule');
        $rule->setPayload($condition);
        new DishGoodsRuleSubscriber()->wrap(new EntityLoadedEvent(new RuleDefinition(), [$rule], Context::createDefaultContext()));

        $payload = $rule->getPayload();
        \assert($payload instanceof Rule);

        return $payload;
    }

    /**
     * @param \Closure(string, float): Rule $condition
     */
    private function assertValue(float $value, \Closure $condition, CartRuleScope|LineItemScope $scope): void
    {
        $step = \in_array($condition(Rule::OPERATOR_EQ, 0)->getName(), [GoodsCountRule::RULE_NAME, LineItemGoodsTotalRule::RULE_NAME], true) ? 1 : 0.01;
        $matches = static fn (string $operator, float $compared): bool => $condition($operator, $compared)->match($scope);

        $this->assertTrue($matches(Rule::OPERATOR_EQ, $value), 'equals ' . $value);
        $this->assertTrue($matches(Rule::OPERATOR_GTE, $value), 'from ' . $value);
        $this->assertFalse($matches(Rule::OPERATOR_LT, $value), 'not below ' . $value);
        $this->assertFalse($matches(Rule::OPERATOR_GTE, $value + $step), 'not from ' . ($value + $step));
        $this->assertTrue($matches(Rule::OPERATOR_LT, $value + $step), 'below ' . ($value + $step));
    }

    private static function condition(string $condition, string $operator, float $value, ?Rule $filter): FilterRule
    {
        $rule = match ($condition) {
            'price' => new GoodsPriceRule($operator, $value),
            'count' => new GoodsCountRule($operator, (int) $value),
            'quantity' => new LineItemGoodsTotalRule($operator, (int) $value),
            default => throw new \LogicException($condition),
        };
        if ($filter !== null) {
            $rule->addRule($filter);
        }

        return $rule;
    }

    private function cart(string $name): Cart
    {
        $pizza = fn (): LineItem => $this->plain('plain', 7, payload: ['categoryIds' => [self::PIZZA]])->setDeliveryInformation(self::weight(0.5));

        return $this->calculate(true, match ($name) {
            'plain' => [$pizza(), $this->cola()],
            'without extras' => [$this->configured('pizzas', 1, $this->pizza(1))],
            'with extras' => [$this->pizzas(1)],
            'quantity 2' => [$this->pizzas(2)],
            'mixed', 'voucher' => [$this->pizzas(2), $pizza(), $this->cola()],
            default => throw new \LogicException($name),
        }, $name === 'voucher' ? [$this->discount('absolute', 2)] : []);
    }

    private function pizzas(int $quantity): LineItem
    {
        return $this->configured(
            'pizzas',
            $quantity,
            $this->pizza($quantity),
            $this->plain('salami', 1.5, $quantity, payload: [
                'categoryIds' => [self::EXTRAS],
                'tagIds' => ['topping'],
                'propertyIds' => ['pork'],
                'manufacturerId' => 'butcher',
            ])->setDeliveryInformation(self::weight(0.1)),
        );
    }

    private function pizza(int $quantity): LineItem
    {
        return $this->plain('pizza', 7, $quantity, payload: [
            'categoryIds' => [self::PIZZA],
            'tagIds' => ['lunch'],
            'propertyIds' => ['vegetarian'],
            'manufacturerId' => 'kitchen',
        ])->setDeliveryInformation(self::weight(0.5));
    }

    private function cola(): LineItem
    {
        return $this->plain('cola', 2.5, 1, 19, ['categoryIds' => [self::DRINKS]])->setDeliveryInformation(self::weight(0.2));
    }

    private static function weight(float $weight): DeliveryInformation
    {
        return new DeliveryInformation(100, $weight, false);
    }
}
