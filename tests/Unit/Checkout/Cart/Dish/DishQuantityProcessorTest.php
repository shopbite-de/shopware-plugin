<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Dish;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\Dish\DishLineItemCollector;
use ShopBite\Checkout\Cart\Dish\DishLineItemException;
use ShopBite\Checkout\Cart\Dish\DishMergeSubscriber;
use ShopBite\Checkout\Cart\Dish\DishPartIdCollector;
use ShopBite\Checkout\Cart\Dish\DishQuantityProcessor;
use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use ShopBite\Tests\Unit\Checkout\Cart\Promotion\PromotionServices;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartDataCollectorInterface;
use Shopware\Core\Checkout\Cart\CartProcessorInterface;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\Event\BeforeLineItemAddedEvent;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Product\Cart\ProductCartProcessor;
use Shopware\Core\Content\Product\Cart\ProductGatewayInterface;
use Shopware\Core\Content\Product\Cart\ProductLineItemValidator;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\Tax\TaxCollection;

/**
 * Dishes with parts of limited quantity, on Shopware's real product and container processors. A
 * limit is [minimum purchase, maximum purchase or stock, purchase steps].
 */
#[CoversClass(DishMergeSubscriber::class)]
#[CoversClass(DishQuantityProcessor::class)]
class DishQuantityProcessorTest extends TestCase
{
    use PromotionServices;

    private const string PIZZA = '0190a1b2c3d4e5f60718293a4b5c6d01';
    private const string SALAMI = '0190a1b2c3d4e5f60718293a4b5c6d02';
    private const string OLIVES = '0190a1b2c3d4e5f60718293a4b5c6d03';

    private const string CREATED = '2026-01-01 00:00:00.000';
    private const array NAMES = [self::PIZZA => 'Pizza', self::SALAMI => 'Salami', self::OLIVES => 'Oliven'];
    private const array PRICES = [self::PIZZA => 7.0, self::SALAMI => 1.5, self::OLIVES => 1.0];
    private const array TAXES = [self::PIZZA => 7, self::SALAMI => 7, self::OLIVES => 19];

    /** @var array<string, array{int, int, int}> product id => limit */
    private array $limits = [];

    /** @var array<string, array<int, float>> product id => price from a quantity on */
    private array $graduated = [];

    /** @var list<list<string>> product ids of each call to Shopware's product gateway */
    private array $loaded = [];

    /**
     * @return iterable<string, array{int, array<string, array{int, int, int}>, int, list<string>, list<string>}>
     */
    public static function limits(): iterable
    {
        $all = [self::PIZZA, self::SALAMI, self::OLIVES];
        $withoutSalami = [self::PIZZA, self::OLIVES];

        // wanted quantity, limits, resulting quantity, resulting parts, messages
        yield 'no limits' => [3, [], 3, $all, []];
        yield 'enough stock' => [2, [self::SALAMI => [1, 2, 1]], 2, $all, []];
        yield 'too little stock of the product' => [3, [self::PIZZA => [1, 2, 1]], 2, $all, ['product-stock-reached Pizza 2']];
        yield 'too little stock of an extra' => [2, [self::SALAMI => [1, 1, 1]], 1, $all, ['product-stock-reached Salami 1']];
        yield 'too little stock of two extras' => [5, [self::SALAMI => [1, 3, 1], self::OLIVES => [1, 2, 1]], 2, $all, ['product-stock-reached Salami 3', 'product-stock-reached Oliven 2']];
        yield 'product sold out' => [2, [self::PIZZA => [1, 0, 1]], 0, [], ['product-out-of-stock Pizza']];
        yield 'extra sold out' => [2, [self::SALAMI => [1, 0, 1]], 2, $withoutSalami, ['product-out-of-stock Salami']];
        yield 'less stock of an extra than its minimum purchase' => [1, [self::SALAMI => [2, 1, 1]], 1, $withoutSalami, ['product-out-of-stock Salami']];
        yield 'minimum purchase of the product' => [1, [self::PIZZA => [2, 100, 1]], 2, $all, ['min-order-quantity Pizza 2']];
        yield 'minimum purchase of an extra' => [1, [self::SALAMI => [2, 100, 1]], 2, $all, ['min-order-quantity Salami 2']];
        yield 'minimum purchase reached' => [2, [self::SALAMI => [2, 100, 1]], 2, $all, []];
        yield 'purchase steps of the product' => [4, [self::PIZZA => [1, 99, 2]], 3, $all, ['purchase-steps-quantity Pizza 3']];
        yield 'purchase steps of an extra' => [5, [self::SALAMI => [2, 100, 2]], 4, $all, ['purchase-steps-quantity Salami 4']];
        yield 'maximum purchase' => [9, [self::SALAMI => [1, 4, 1]], 4, $all, ['product-stock-reached Salami 4']];
        yield 'quantity that only both limits together give' => [5, [self::PIZZA => [2, 100, 2], self::SALAMI => [1, 3, 1]], 2, $all, ['purchase-steps-quantity Pizza 2', 'product-stock-reached Salami 3']];
        yield 'extra that fits no quantity of the dish' => [1, [self::PIZZA => [2, 100, 1], self::SALAMI => [1, 1, 1]], 2, $withoutSalami, ['min-order-quantity Pizza 2', 'product-out-of-stock Salami']];
        yield 'adjusted extra that then fits no quantity of the dish' => [3, [self::PIZZA => [2, 100, 1], self::SALAMI => [1, 1, 1]], 3, $withoutSalami, ['product-out-of-stock Salami']];
        yield 'raised extra that then fits no quantity of the dish' => [1, [self::PIZZA => [1, 3, 1], self::SALAMI => [5, 100, 1]], 1, $withoutSalami, ['product-out-of-stock Salami']];
        yield 'product sold out, extra limited' => [2, [self::PIZZA => [1, 0, 1], self::SALAMI => [1, 1, 1]], 0, [], ['product-out-of-stock Pizza']];
    }

    /**
     * @param array<string, array{int, int, int}> $limits
     * @param list<string>                        $parts
     * @param list<string>                        $messages
     */
    #[DataProvider('limits')]
    public function testAddedDish(int $wanted, array $limits, int $quantity, array $parts, array $messages): void
    {
        $this->limits = $limits;

        $cart = $this->calculated($this->cart($this->dish($wanted)));

        $this->assertDish($cart, $quantity, $parts);
        $this->assertEqualsCanonicalizing($messages, $this->messages($cart));
        $this->assertSettled($cart);
    }

    /**
     * @param array<string, array{int, int, int}> $limits
     * @param list<string>                        $parts
     * @param list<string>                        $messages
     */
    #[DataProvider('limits')]
    public function testLimitsThatChangeWhileTheDishIsInTheCart(int $wanted, array $limits, int $quantity, array $parts, array $messages): void
    {
        $cart = $this->calculated($this->cart($this->dish($wanted)));
        $this->assertDish($cart, $wanted, [self::PIZZA, self::SALAMI, self::OLIVES]);

        $this->limits = $limits;
        $cart = $this->calculated($cart, productsChanged: true);

        $this->assertDish($cart, $quantity, $parts);
        $this->assertEqualsCanonicalizing($messages, $this->messages($cart));
        $this->assertSettled($cart);
    }

    /**
     * @param array<string, array{int, int, int}> $limits
     * @param list<string>                        $parts
     * @param list<string>                        $messages
     */
    #[DataProvider('limits')]
    public function testChangedQuantity(int $wanted, array $limits, int $quantity, array $parts, array $messages): void
    {
        $cart = $this->calculated($this->cart($this->dish(7)));
        $this->limits = $limits;
        $this->changeQuantity($cart, 'dish', $wanted);

        $cart = $this->calculated($cart, productsChanged: true);

        $this->assertDish($cart, $quantity, $parts);
        $this->assertEqualsCanonicalizing($messages, $this->messages($cart));
        $this->assertSettled($cart);
    }

    public function testDishesThatShareAPartAreCheckedOneByOneLikePlainProducts(): void
    {
        $this->limits = [self::PIZZA => [1, 3, 1]];
        $other = $this->dish(2, 'other', [self::PIZZA]);
        $plain = new LineItem(self::PIZZA, LineItem::PRODUCT_LINE_ITEM_TYPE, self::PIZZA, 4);
        $plain->setStackable(true);

        $cart = $this->calculated($this->cart($this->dish(5), $other, $plain));

        $this->assertEquals(['dish' => 3, 'other' => 2, self::PIZZA => 3], array_map(static fn (LineItem $item): int => $item->getQuantity(), $cart->getLineItems()->getElements()));
        $this->assertSame(['product-stock-reached Pizza 3'], $this->messages($cart));
        $this->assertSettled($cart);
    }

    public function testShopwareBlocksTheOrderWhileDishesTogetherExceedTheStock(): void
    {
        $this->limits = [self::PIZZA => [1, 3, 1]];
        $cart = $this->calculated($this->cart($this->dish(2), $this->dish(2, 'other', [self::PIZZA])));
        $this->assertSame([], $this->messages($cart));

        new ProductLineItemValidator()->validate($cart, new ErrorCollection(), $this->context());

        $this->assertSame(['product-stock-reached Pizza 3'], $this->messages($cart));
        $this->assertTrue($cart->getErrors()->blockOrder());
        $this->assertSame(2, $cart->get('dish')?->getQuantity());
    }

    public function testMessageStaysWhenAnotherLineItemCausedItToo(): void
    {
        $this->limits = [self::PIZZA => [2, 100, 1], self::SALAMI => [1, 1, 1]];
        $plain = new LineItem(self::SALAMI, LineItem::PRODUCT_LINE_ITEM_TYPE, self::SALAMI, 2);
        $plain->setStackable(true);

        $cart = $this->calculated($this->cart($this->dish(3), $plain));

        $this->assertSame(3, $cart->get('dish')?->getQuantity());
        $this->assertSame(1, $cart->get(self::SALAMI)?->getQuantity());
        $this->assertEqualsCanonicalizing(['product-stock-reached Salami 1', 'product-out-of-stock Salami'], $this->messages($cart));
    }

    public function testStoredDishWithoutReferencedIdGoesWithItsSoldOutProduct(): void
    {
        $dish = $this->dish(2);
        $dish->setReferencedId(null);
        $this->limits = [self::PIZZA => [1, 0, 1]];

        $cart = $this->calculated($this->cart($dish));

        $this->assertDish($cart, 0, []);
        $this->assertSame(['product-out-of-stock Pizza'], $this->messages($cart));
    }

    public function testPartsAreNotStackableAfterAFailedCheck(): void
    {
        $dish = $this->dish(2);
        $failing = $this->createStubForIntersectionOfInterfaces([CartDataCollectorInterface::class, CartProcessorInterface::class]);
        $failing->method('collect')->willReturnCallback(function () use ($dish): never {
            $this->assertTrue($dish->getChildren()->first()?->isStackable());
            throw new \RuntimeException('no database');
        });

        try {
            new DishQuantityProcessor($failing)->collect(new CartDataCollection(), $this->cart($dish), $this->context(), new CartBehavior());
            $this->fail('The failure is not hidden.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('no database', $exception->getMessage());
        }

        foreach ($dish->getChildren() as $part) {
            $this->assertFalse($part->isStackable());
        }
    }

    public function testMergeAboveTheMaximumNumberOfPartsIsRefused(): void
    {
        $cart = $this->cart($this->dish(1, parts: [self::PIZZA, ...self::extras('a', 20)]));

        try {
            $this->add($cart, $this->dish(1, parts: [self::PIZZA, ...self::extras('b', 10)]));
            $this->fail('31 parts are too many.');
        } catch (DishLineItemException $exception) {
            $this->assertSame(400, $exception->getStatusCode());
        }
        $this->assertCount(21, $cart->get('dish')?->getChildren() ?? []);
    }

    public function testMergeUpToTheMaximumNumberOfPartsKeepsEveryExtra(): void
    {
        $cart = $this->cart($this->dish(1, parts: [self::PIZZA, ...self::extras('a', 20)]));

        $this->add($cart, $this->dish(1, parts: [self::PIZZA, ...self::extras('b', 9)]));

        $this->assertCount(30, $cart->get('dish')?->getChildren() ?? []);
    }

    public function testMergeKeepsAnExtraWhoseIdIsTaken(): void
    {
        $cart = $this->cart($this->dish(1, parts: [self::PIZZA, self::SALAMI]));
        $added = $this->dish(1, parts: [self::PIZZA, self::OLIVES]);
        $added->getChildren()->get(self::OLIVES)?->setId(self::SALAMI);

        $this->add($cart, $added);

        $this->assertSame([self::PIZZA, self::SALAMI, self::OLIVES], array_values($cart->get('dish')?->getChildren()->getReferenceIds() ?? []));
    }

    /**
     * @return list<string> product ids
     */
    private static function extras(string $prefix, int $count): array
    {
        return array_map(static fn (int $number): string => md5($prefix . $number), range(1, $count));
    }

    public function testPriceIsTheOneOfTheNewQuantity(): void
    {
        $this->graduated = [self::SALAMI => [1 => 1.5, 3 => 1.2]];
        $cart = $this->calculated($this->cart($this->dish(3)));
        $this->assertSame(27.6, $cart->getPrice()->getTotalPrice());

        $this->limits = [self::PIZZA => [1, 2, 1]];
        $cart = $this->calculated($cart, productsChanged: true);

        $this->assertSame(19.0, $cart->getPrice()->getTotalPrice());
        $this->assertSettled($cart);
    }

    public function testPriceIsTheOneOfTheNewQuantityWithoutAChangedProduct(): void
    {
        $this->graduated = [self::SALAMI => [1 => 1.5, 3 => 1.2]];
        $this->limits = [self::PIZZA => [1, 4, 1]];
        $cart = $this->calculated($this->cart($this->dish(2)));
        $this->assertSame(19.0, $cart->getPrice()->getTotalPrice());

        $cart->get('dish')?->setQuantity(9);
        $cart = $this->calculated($cart);

        $this->assertSame(4, $cart->get('dish')?->getQuantity());
        $this->assertSame(36.8, $cart->getPrice()->getTotalPrice());
        $this->assertSettled($cart);
    }

    /**
     * @return iterable<string, array{int, int, float}>
     */
    public static function quantityChanges(): iterable
    {
        yield 'up into the next step' => [2, 3, 26.1];
        yield 'up over two steps' => [1, 5, 42.5];
        yield 'up within a step' => [3, 4, 34.8];
        yield 'down into the step before' => [3, 2, 19.0];
        yield 'down over two steps' => [6, 1, 9.5];
    }

    #[DataProvider('quantityChanges')]
    public function testChangedQuantityReadsTheGraduatedPricesOfAllParts(int $from, int $to, float $total): void
    {
        $this->graduated = [self::PIZZA => [1 => 7.0, 3 => 6.5], self::SALAMI => [1 => 1.5, 3 => 1.2, 5 => 1.0]];
        $cart = $this->calculated($this->cart($this->dish($from)));

        $this->changeQuantity($cart, 'dish', $to);
        $cart = $this->calculated($cart);

        $this->assertSame($total, $cart->getPrice()->getTotalPrice());
        $this->assertSame($this->partPrices($this->calculated($this->cart($this->dish($to)))), $this->partPrices($cart));
        $this->assertSettled($cart);
    }

    public function testAddingADishAgainReadsTheGraduatedPriceOfTheSum(): void
    {
        $this->graduated = [self::SALAMI => [1 => 1.5, 3 => 1.2]];
        $cart = $this->calculated($this->cart($this->dish(2)));

        $this->add($cart, $this->dish(1));
        $cart = $this->calculated($cart);

        $this->assertSame(27.6, $cart->getPrice()->getTotalPrice());
        $this->assertSettled($cart);
    }

    public function testDishesThatShareAnExtraHaveTheGraduatedPriceOfTheirOwnQuantity(): void
    {
        $this->graduated = [self::SALAMI => [1 => 1.5, 3 => 1.2]];
        $cart = $this->calculated($this->cart($this->dish(2), $this->dish(2, 'other')));

        $this->changeQuantity($cart, 'dish', 3);
        $cart = $this->calculated($cart);

        $this->assertSame(27.6, $cart->get('dish')?->getPrice()?->getTotalPrice());
        $this->assertSame(19.0, $cart->get('other')?->getPrice()?->getTotalPrice());
        $this->assertSettled($cart);
    }

    public function testChangedQuantityReadsAPriceThatChangedMeanwhile(): void
    {
        $this->graduated = [self::SALAMI => [1 => 1.5, 3 => 1.2]];
        $cart = $this->calculated($this->cart($this->dish(2)));

        $this->graduated = [self::SALAMI => [1 => 1.5, 3 => 1.1]];
        $this->changeQuantity($cart, 'dish', 3);
        $cart = $this->calculated($cart);

        $this->assertSame(27.3, $cart->getPrice()->getTotalPrice());
        $this->assertSettled($cart);
    }

    public function testProductsAreLoadedOnceForAChangedDishAndNotForAnUnchangedOne(): void
    {
        $cart = $this->calculated($this->cart($this->dish(2), $this->dish(2, 'other', [self::PIZZA])));

        $this->loaded = [];
        $cart = $this->calculated($cart);
        $this->assertSame([], $this->loaded);

        $this->changeQuantity($cart, 'dish', 3);
        $cart = $this->calculated($cart);
        $this->assertSame([[self::PIZZA, self::SALAMI, self::OLIVES]], $this->loaded);

        $this->loaded = [];
        $this->calculated($cart);
        $this->assertSame([], $this->loaded);
    }

    public function testPartsAreOnlyStackableForTheStockCheck(): void
    {
        $this->limits = [self::SALAMI => [1, 1, 1]];

        $cart = $this->calculated($this->cart($this->dish(2)));

        foreach ($cart->get('dish')?->getChildren() ?? [] as $part) {
            $this->assertFalse($part->isStackable());
        }
        $this->assertTrue($cart->get('dish')?->isStackable());
    }

    public function testStoredOrdersKeepTheirQuantities(): void
    {
        $this->limits = [self::SALAMI => [1, 1, 1]];

        $cart = $this->calculated($this->cart($this->dish(2)), new CartBehavior([ProductCartProcessor::SKIP_PRODUCT_STOCK_VALIDATION => true]));

        $this->assertDish($cart, 2, [self::PIZZA, self::SALAMI, self::OLIVES]);
        $this->assertSame([], $this->messages($cart));
    }

    public function testSoldOutExtraIsReportedAgainWhenTheDishIsAddedAgain(): void
    {
        $this->limits = [self::SALAMI => [1, 0, 1]];
        $cart = $this->nextRequest($this->calculated($this->cart($this->dish(1))));
        $this->assertSame([], $this->messages($cart));

        $this->add($cart, $this->dish(1));
        $cart = $this->calculated($cart);

        $this->assertDish($cart, 2, [self::PIZZA, self::OLIVES]);
        $this->assertSame(['product-out-of-stock Salami'], $this->messages($cart));
        $this->assertSettled($cart);
    }

    public function testExtraIsBackWhenTheDishIsAddedAgain(): void
    {
        $this->limits = [self::SALAMI => [1, 0, 1]];
        $cart = $this->nextRequest($this->calculated($this->cart($this->dish(1))));

        $this->limits = [];
        $this->add($cart, $this->dish(1));
        $cart = $this->calculated($cart);

        $this->assertDish($cart, 2, [self::PIZZA, self::OLIVES, self::SALAMI]);
        $this->assertSame([], $this->messages($cart));
    }

    public function testAddingAnUnchangedDishAgainOnlyRaisesItsQuantity(): void
    {
        $cart = $this->calculated($this->cart($this->dish(1)));
        $ids = $cart->get('dish')?->getChildren()->getKeys();

        $this->add($cart, $this->dish(2));
        $cart = $this->calculated($cart);

        $this->assertDish($cart, 3, [self::PIZZA, self::SALAMI, self::OLIVES]);
        $this->assertSame($ids, $cart->get('dish')?->getChildren()->getKeys());
    }

    /**
     * @param list<string> $parts product ids
     */
    private function dish(int $quantity, string $id = 'dish', array $parts = [self::PIZZA, self::SALAMI, self::OLIVES]): LineItem
    {
        return new ContainerLineItemFactory()->create([
            'id' => $id,
            'type' => ContainerLineItemFactory::TYPE,
            'quantity' => $quantity,
            'children' => array_map(static fn (string $part): array => [
                'id' => $part === self::PIZZA ? bin2hex(random_bytes(16)) : $part,
                'referencedId' => $part,
                'quantity' => $quantity,
            ], $parts),
        ], $this->context());
    }

    private function cart(LineItem ...$items): Cart
    {
        $cart = new Cart('test');
        foreach ($items as $item) {
            $cart->add($item);
        }

        return $cart;
    }

    /** As CartItemAddRoute. */
    private function add(Cart $cart, LineItem $item): void
    {
        $merged = $cart->has($item->getId());
        $cart->add($item);
        new DishMergeSubscriber()->addMissingExtras(new BeforeLineItemAddedEvent($item, $cart, $this->context(), $merged));
    }

    /** As LineItemFactoryRegistry::updateLineItem(). */
    private function changeQuantity(Cart $cart, string $id, int $quantity): void
    {
        $dish = $cart->get($id);
        $this->assertNotNull($dish);
        $dish->setQuantity($quantity);
        $dish->markModified();
    }

    /**
     * @return array<string, array{float|null, float|null}> product id => unit price, total
     */
    private function partPrices(Cart $cart): array
    {
        $prices = [];
        foreach ($cart->get('dish')?->getChildren() ?? [] as $part) {
            $prices[(string) $part->getReferencedId()] = [$part->getPrice()?->getUnitPrice(), $part->getPrice()?->getTotalPrice()];
        }

        return $prices;
    }

    /** Shopware stores a cart without the messages it has shown. */
    private function nextRequest(Cart $cart): Cart
    {
        $cart->setErrors(new ErrorCollection());

        return $cart;
    }

    /**
     * Calculates a cart twice, as CartRuleLoader does at least, each time in the order of
     * Shopware's Processor.
     */
    private function calculated(Cart $original, CartBehavior $behavior = new CartBehavior(), bool $productsChanged = false): Cart
    {
        $context = $this->context();
        $context->method('getTaxRules')->willReturn(new TaxCollection());
        if ($productsChanged) {
            foreach ($original->getLineItems()->getFlat() as $item) {
                $item->setDataTimestamp(null);
            }
        }

        $repository = $this->createStub(SalesChannelRepository::class);
        $repository->method('search')->willReturnCallback(function (): EntitySearchResult {
            $result = $this->createStub(EntitySearchResult::class);
            $result->method('getEntities')->willReturn($this->products(array_keys(self::NAMES)));

            return $result;
        });
        $products = new DishQuantityProcessor($this->productProcessor());
        $dishes = new DishLineItemCollector($repository);

        $data = new CartDataCollection();
        for ($round = 0; $round < 2; ++$round) {
            new DishPartIdCollector()->collect($data, $original, $context, $behavior);
            $products->collect($data, $original, $context, $behavior);
            $dishes->collect($data, $original, $context, $behavior);

            $cart = new Cart('test');
            $cart->addErrors(...array_values($original->getErrors()->getPersistent()->getElements()));
            $products->process($data, $original, $cart, $context, $behavior);
            $this->containers()->process($data, $original, $cart, $context, $behavior);
            $this->setAmount($cart, $context);
            $original = $cart;
        }
        foreach ($original->getLineItems()->getFlat() as $item) {
            $item->markUnmodified();
        }

        return $original;
    }

    private function productProcessor(): ProductCartProcessor
    {
        $gateway = $this->createStub(ProductGatewayInterface::class);
        $gateway->method('get')->willReturnCallback(function (array $ids): ProductCollection {
            $this->loaded[] = array_values(array_unique($ids));

            return $this->products($ids);
        });

        // No product was written since: Shopware loads only new and modified ones.
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn(array_fill_keys(array_keys(self::NAMES), self::CREATED));

        // The arguments differ between the supported Shopware versions.
        $arguments = [];
        foreach (new \ReflectionMethod(ProductCartProcessor::class, '__construct')->getParameters() as $parameter) {
            $type = $parameter->getType();
            \assert($type instanceof \ReflectionNamedType);
            /** @var class-string $class */
            $class = $type->getName();
            $arguments[] = match ($parameter->getName()) {
                'productGateway' => $gateway,
                'calculator' => $this->quantityPrices(),
                'connection' => $connection,
                default => $this->createStub($class),
            };
        }

        return new ProductCartProcessor(...$arguments);
    }

    /**
     * @param array<string> $ids
     */
    private function products(array $ids): ProductCollection
    {
        $products = new ProductCollection();
        foreach ($ids as $id) {
            [$min, $max, $steps] = $this->limits[$id] ?? [1, 100, 1];
            $product = new SalesChannelProductEntity();
            $product->setId($id);
            $product->setUniqueIdentifier($id);
            $product->setProductNumber('SW-' . $id);
            $product->setTranslated(['name' => self::NAMES[$id]]);
            $product->setCreatedAt(new \DateTimeImmutable(self::CREATED));
            $product->setStock($max);
            $product->setIsCloseout(true);
            $product->setChildCount(0);
            // Shopware 6.7.5.1 tells a physical product by its state, later versions by its type.
            if (method_exists($product, 'setType')) {
                $product->setType('physical');
            }
            $product->setStates(['is-physical']);
            $product->setMinPurchase($min);
            $product->setPurchaseSteps($steps);
            $product->setCalculatedMaxPurchase($max);
            $product->setCalculatedPrice($this->price($id, self::PRICES[$id], 1));
            $tiers = $this->graduated[$id] ?? [];
            $froms = array_keys($tiers);
            $prices = [];
            foreach ($froms as $index => $from) {
                $prices[] = $this->price($id, $tiers[$from], isset($froms[$index + 1]) ? $froms[$index + 1] - 1 : \PHP_INT_MAX);
            }
            $product->setCalculatedPrices(new PriceCollection($prices));
            $products->add($product);
        }

        return $products;
    }

    private function price(string $id, float $price, int $quantity): CalculatedPrice
    {
        return new CalculatedPrice($price, $price, new CalculatedTaxCollection(), new TaxRuleCollection([new TaxRule(self::TAXES[$id])]), $quantity);
    }

    /**
     * The dish and all its parts have the quantity, price and taxes are the ones of a dish added
     * with it.
     *
     * @param list<string> $parts product ids
     */
    private function assertDish(Cart $cart, int $quantity, array $parts): void
    {
        $dish = $cart->get('dish');
        if ($parts === []) {
            $this->assertNull($dish);
            $this->assertSame(0.0, $cart->getPrice()->getTotalPrice());

            return;
        }

        $this->assertNotNull($dish);
        $this->assertSame($quantity, $dish->getQuantity());
        $this->assertSame($parts, array_values($dish->getChildren()->getReferenceIds()));
        $taxes = [];
        foreach ($dish->getChildren() as $part) {
            $id = (string) $part->getReferencedId();
            $this->assertSame($quantity, $part->getQuantity(), 'quantity of ' . $id);
            $this->assertSame($quantity * self::PRICES[$id], $part->getPrice()?->getTotalPrice(), 'price of ' . $id);
            $taxes[self::TAXES[$id]] = ($taxes[self::TAXES[$id]] ?? 0) + $quantity * self::PRICES[$id];
        }
        $this->assertSame((float) array_sum($taxes), $dish->getPrice()?->getTotalPrice());
        $this->assertSame((float) array_sum($taxes), $cart->getPrice()->getTotalPrice());
        foreach ($taxes as $rate => $total) {
            $this->assertEqualsWithDelta($total * $rate / (100 + $rate), $dish->getPrice()?->getCalculatedTaxes()->get((string) $rate)?->getTax(), 0.011);
        }
        $this->assertSame('Pizza' . implode('', array_map(static fn (string $id): string => ' +' . self::NAMES[$id], \array_slice($parts, 1))), $dish->getLabel());
    }

    /** A second call to the cart changes nothing more and has nothing new to say. */
    private function assertSettled(Cart $cart): void
    {
        $before = $this->snapshot($cart);
        foreach ([false, true] as $productsChanged) {
            $cart = $this->calculated($this->nextRequest($cart), productsChanged: $productsChanged);
            $this->assertSame($before, $this->snapshot($cart));
            $this->assertSame([], $this->messages($cart));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Cart $cart): array
    {
        return ['total' => $cart->getPrice()->getTotalPrice()]
            + array_map(static fn (LineItem $item): array => [$item->getLabel(), ...$item->getHashContent()], $cart->getLineItems()->getElements());
    }

    /**
     * @return list<string>
     */
    private function messages(Cart $cart): array
    {
        $messages = [];
        foreach ($cart->getErrors() as $error) {
            $parameters = $error->getParameters();
            $messages[] = trim($error->getMessageKey() . ' ' . $parameters['name'] . ' ' . ($parameters['quantity'] ?? ''));
        }

        return $messages;
    }
}
