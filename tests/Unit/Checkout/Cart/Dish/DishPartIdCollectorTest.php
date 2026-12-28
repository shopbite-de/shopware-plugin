<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Dish;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\Dish\DishMergeSubscriber;
use ShopBite\Checkout\Cart\Dish\DishPartIdCollector;
use ShopBite\Checkout\Cart\LineItemFactoryHandler\ContainerLineItemFactory;
use ShopBite\Tests\Unit\Checkout\Cart\Promotion\PromotionServices;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartDataCollectorInterface;
use Shopware\Core\Checkout\Cart\Event\BeforeLineItemAddedEvent;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\Order\OrderPersister;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\System\Currency\CurrencyEntity;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Carts whose dishes have parts with the same ids, stored as an order by Shopware's own order
 * persister, converter and line item transformer. Only the repository behind them is a stub.
 *
 * Carts are written as dish id => [part id => product]. A part whose id has to change is expected
 * under `self::own(<dish id>, <old id>)`.
 */
#[CoversClass(DishPartIdCollector::class)]
class DishPartIdCollectorTest extends TestCase
{
    use PromotionServices;

    private const array PRICES = ['pizza' => 7.0, 'pasta' => 8.0, 'salami' => 1.5, 'olives' => 1.0];

    /**
     * @return iterable<string, array{0: list<array{0: string, 1: string, 2?: mixed}>, 1: array<string, array<string, string>>, 2?: array<string, int>}>
     */
    public static function carts(): iterable
    {
        $salami = ['main' => 'pizza', 'extra' => 'salami'];
        $olives = ['main' => 'pizza', 'extra' => 'olives'];
        $pasta = ['main' => 'pasta', 'extra' => 'salami'];
        $ownOlives = [self::own('b', 'main') => 'pizza', self::own('b', 'extra') => 'olives'];

        // steps, expected parts, expected quantities other than 1
        yield 'unique ids stay' => [
            [['add', 'a', $salami], ['add', 'b', ['main-2' => 'pizza', 'extra-2' => 'olives']]],
            ['a' => $salami, 'b' => ['main-2' => 'pizza', 'extra-2' => 'olives']],
        ];
        yield 'same ids in two dishes, one product with different extras' => [
            [['add', 'a', $salami], ['add', 'b', $olives]],
            ['a' => $salami, 'b' => $ownOlives],
        ];
        yield 'only the extra has the same id' => [
            [['add', 'a', $salami], ['add', 'b', ['main-2' => 'pasta', 'extra' => 'salami']]],
            ['a' => $salami, 'b' => ['main-2' => 'pasta', self::own('b', 'extra') => 'salami']],
        ];
        yield 'same ids in three dishes' => [
            [['add', 'a', $salami], ['add', 'b', $olives], ['add', 'c', $pasta]],
            ['a' => $salami, 'b' => $ownOlives, 'c' => [self::own('c', 'main') => 'pasta', self::own('c', 'extra') => 'salami']],
        ];
        yield 'part id is the id of its own dish' => [
            [['add', 'a', ['a' => 'pizza', 'extra' => 'salami']]],
            ['a' => [self::own('a', 'a') => 'pizza', 'extra' => 'salami']],
        ];
        yield 'part id is the id of a dish added later' => [
            [['add', 'a', ['b' => 'pizza', 'extra' => 'salami']], ['add', 'b', ['main' => 'pizza']]],
            ['a' => [self::own('a', 'b') => 'pizza', 'extra' => 'salami'], 'b' => ['main' => 'pizza']],
        ];
        yield 'part id is the id of a plain product added later' => [
            [['add', 'a', ['main' => 'pizza', 'cola' => 'salami']], ['plain', 'cola']],
            ['a' => ['main' => 'pizza', self::own('a', 'cola') => 'salami'], 'cola' => []],
        ];
        yield 'the new id is taken' => [
            [['add', 'a', $salami], ['add', 'b', ['main' => 'pizza', self::own('b', 'main') => 'olives']]],
            ['a' => $salami, 'b' => [self::own('b', self::own('b', 'main')) => 'pizza', self::own('b', 'main') => 'olives']],
        ];
        // Shopware's list of line items renumbers these keys.
        yield 'numbers as ids' => [
            [['add', 'a', ['1' => 'pizza', '2' => 'salami']], ['add', 'b', ['3' => 'pizza', '4' => 'olives']]],
            [
                'a' => [self::own('a', '1') => 'pizza', self::own('a', '2') => 'salami'],
                'b' => [self::own('b', '3') => 'pizza', self::own('b', '4') => 'olives'],
            ],
        ];
        yield 'same configuration again' => [
            [['add', 'a', $salami], ['add', 'b', $olives], ['add', 'b', $olives]],
            ['a' => $salami, 'b' => $ownOlives],
            ['b' => 2],
        ];
        yield 'changed quantity' => [
            [['add', 'a', $salami], ['add', 'b', $olives], ['update', 'b', ['quantity' => 3]]],
            ['a' => $salami, 'b' => $ownOlives],
            ['b' => 3],
        ];
        yield 'new children with the ids of the first request' => [
            [['add', 'a', $salami], ['add', 'b', $olives], ['update', 'b', ['children' => $pasta]]],
            ['a' => $salami, 'b' => [self::own('b', 'main') => 'pasta', self::own('b', 'extra') => 'salami']],
        ];
        yield 'new children with the ids of the cart' => [
            [['add', 'a', $salami], ['add', 'b', $olives], ['update', 'b', ['children' => [self::own('b', 'main') => 'pizza']]]],
            ['a' => $salami, 'b' => [self::own('b', 'main') => 'pizza']],
        ];
        yield 'first dish removed' => [
            [['add', 'a', $salami], ['add', 'b', $olives], ['remove', 'a']],
            ['b' => $ownOlives],
        ];
        yield 'sold out extra comes back' => [
            [['add', 'a', $salami], ['add', 'b', $olives], ['sold out', 'b', self::own('b', 'extra')], ['add', 'b', $olives]],
            ['a' => $salami, 'b' => $ownOlives],
            ['b' => 2],
        ];
        // As CartRestorer: the calculated line items of the guest go into the cart of the customer.
        yield 'login merges two carts' => [
            [['add', 'a', $salami], ['add', 'c', $pasta], ['login', '', [['add', 'a', $salami], ['add', 'b', $olives]]]],
            [
                'a' => $salami,
                'c' => [self::own('c', 'main') => 'pasta', self::own('c', 'extra') => 'salami'],
                'b' => $ownOlives,
            ],
            ['a' => 2],
        ];
    }

    /**
     * @param list<array{0: string, 1: string, 2?: mixed}> $steps
     * @param array<string, array<string, string>>         $expected
     * @param array<string, int>                           $quantities
     */
    #[DataProvider('carts')]
    public function testEveryPartIsOrdered(array $steps, array $expected, array $quantities = []): void
    {
        $cart = $this->cart($steps, calculateEachStep: true);

        $this->assertOrder($expected, $quantities, $cart);
        $this->assertCart($expected, $quantities, $cart);
        $this->assertCart($expected, $quantities, $this->calculated($this->stored($cart)));
    }

    /**
     * A cart as an older version of the plugin left it: nothing was changed in it so far.
     */
    public function testStoredCartIsOrderedCompletely(): void
    {
        $parts = ['main' => 'pizza', 'extra' => 'salami'];
        $stored = $this->stored($this->cart([['add', 'a', $parts], ['add', 'b', $parts]], calculateEachStep: false));
        $expected = ['a' => $parts, 'b' => [self::own('b', 'main') => 'pizza', self::own('b', 'extra') => 'salami']];

        // Reading a cart calculates it but does not always store it: each request starts anew.
        $this->assertOrder($expected, [], $this->calculated($this->stored($stored)));
        $this->assertCart($expected, [], $this->calculated($this->stored($stored)));
    }

    public function testPartsKeepTheirQuantityInAnEditedOrder(): void
    {
        $cart = $this->cart([['add', 'a', ['main' => 'pizza']], ['add', 'b', ['main' => 'pizza', 'extra' => 'olives']]], calculateEachStep: false);
        // Shopware allows this in a stored order, but not in LineItem::setChildren().
        $dish = $cart->get('b');
        $dish?->setQuantity(2);
        $dish?->getChildren()->get('extra')?->setStackable(true)->setQuantity(3);

        $dish = $this->calculated($cart)->get('b');

        $this->assertSame(
            [self::own('b', 'main') => 2, 'extra' => 3],
            array_map(static fn (LineItem $part): int => $part->getQuantity(), $dish?->getChildren()->getElements() ?? []),
        );
    }

    private static function own(string $dish, string $id): string
    {
        return md5($dish . '-' . $id);
    }

    /**
     * @param list<array{0: string, 1: string, 2?: mixed}> $steps
     */
    private function cart(array $steps, bool $calculateEachStep): Cart
    {
        $cart = new Cart('test');
        $factory = new ContainerLineItemFactory();
        foreach ($steps as $step) {
            [$action, $id] = $step;
            $value = $step[2] ?? null;
            if ($action === 'add' && \is_array($value)) {
                $this->add($cart, $factory->create(['id' => $id, 'children' => self::children($value)], $this->context()));
            } elseif ($action === 'plain') {
                $this->add($cart, $this->plain($id, 3.0));
            } elseif ($action === 'update' && \is_array($value)) {
                if (\is_array($value['children'] ?? null)) {
                    $value['children'] = self::children($value['children']);
                }
                $dish = $cart->get($id);
                $this->assertNotNull($dish);
                $factory->update($dish, $value, $this->context());
            } elseif ($action === 'remove') {
                $cart->remove($id);
            } elseif ($action === 'sold out' && \is_string($value)) {
                $cart->get($id)?->getChildren()->remove($value);
            } elseif ($action === 'login' && \is_array($value)) {
                /** @var list<array{0: string, 1: string, 2?: mixed}> $value */
                foreach ($this->cart($value, $calculateEachStep)->getLineItems() as $item) {
                    $this->add($cart, $item);
                }
            }
            if ($calculateEachStep) {
                $cart = $this->calculated($cart);
            }
        }

        return $cart;
    }

    /**
     * @param array<array-key, mixed> $parts part id => product
     *
     * @return list<array<string, mixed>>
     */
    private static function children(array $parts): array
    {
        $children = [];
        foreach ($parts as $id => $product) {
            $children[] = ['id' => (string) $id, 'referencedId' => md5((string) $product)];
        }

        return $children;
    }

    /** As CartItemAddRoute. */
    private function add(Cart $cart, LineItem $item): void
    {
        $merged = $cart->has($item->getId());
        $cart->add($item);
        new DishMergeSubscriber()->addMissingExtras(new BeforeLineItemAddedEvent($item, $cart, $this->context(), $merged));
    }

    private function stored(Cart $cart): Cart
    {
        $stored = unserialize(serialize($cart));
        $this->assertInstanceOf(Cart::class, $stored);

        return $stored;
    }

    /**
     * The collectors that run before Shopware's product collector, as registered, then prices.
     */
    private function calculated(Cart $original): Cart
    {
        $context = $this->context();
        $data = new CartDataCollection();
        $behavior = new CartBehavior();
        foreach ($this->firstCollectors() as $collector) {
            $collector->collect($data, $original, $context, $behavior);
        }

        $cart = new Cart('test');
        foreach ($original->getLineItems() as $item) {
            if ($item->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE) {
                $item->setPrice($this->quantityPrices()->calculate(new QuantityPriceDefinition(3.0, new TaxRuleCollection([new TaxRule(7)]), $item->getQuantity()), $context));
                $cart->add($item);
            }
            foreach ($item->getChildren() as $part) {
                $part->setPriceDefinition(new QuantityPriceDefinition($this->price($part), new TaxRuleCollection([new TaxRule(7)]), $part->getQuantity()));
            }
        }
        $this->containers()->process($data, $original, $cart, $context, $behavior);
        $this->setAmount($cart, $context);

        return $cart;
    }

    /**
     * @return list<CartDataCollectorInterface>
     */
    private function firstCollectors(): array
    {
        $container = new ContainerBuilder();
        new XmlFileLoader($container, new FileLocator(\dirname(__DIR__, 5) . '/src/Resources/config'))->load('services.xml');

        $collectors = [];
        /** @var array<class-string, list<array{priority?: int}>> $services */
        $services = $container->findTaggedServiceIds('shopware.cart.collector');
        foreach ($services as $class => $tags) {
            if (($tags[0]['priority'] ?? 0) > 5000) {
                $collector = new $class();
                $this->assertInstanceOf(CartDataCollectorInterface::class, $collector);
                $collectors[] = $collector;
            }
        }

        return $collectors;
    }

    private function price(LineItem $part): float
    {
        foreach (self::PRICES as $product => $price) {
            if (md5($product) === $part->getReferencedId()) {
                return $price;
            }
        }

        $this->fail('Unknown product.');
    }

    /**
     * @param array<string, array<string, string>> $expected
     * @param array<string, int>                   $quantities
     */
    private function assertCart(array $expected, array $quantities, Cart $cart): void
    {
        $parts = [];
        $ids = [];
        foreach ($cart->getLineItems() as $key => $item) {
            $this->assertSame($key, $item->getId());
            $ids[] = $item->getId();
            $parts[$key] = [];
            foreach ($item->getChildren() as $partKey => $part) {
                $this->assertSame((string) $partKey, $part->getId());
                $this->assertSame($quantities[$key] ?? 1, $part->getQuantity());
                $ids[] = $part->getId();
                $parts[$key][$part->getId()] = $part->getReferencedId();
            }
        }

        $this->assertEquals(self::referenced($expected), $parts);
        $this->assertSame(array_unique($ids), $ids);
        // The product of a dish is its first part.
        foreach ($expected as $dish => $products) {
            $this->assertSame(array_keys($products), array_keys($parts[$dish]));
        }
    }

    /**
     * Every dish is in the order with all its parts, whatever their ids are.
     *
     * @param array<string, array<string, string>> $expected
     * @param array<string, int>                   $quantities
     */
    private function assertOrder(array $expected, array $quantities, Cart $cart): void
    {
        $order = $this->order($cart);
        $lineItems = $order['lineItems'] ?? null;
        $this->assertIsArray($lineItems);

        $rows = [];
        foreach ($lineItems as $row) {
            $this->assertIsArray($row);
            $rows[(string) $row['id']] = $row;
        }
        $parts = [];
        $total = 0.0;
        foreach ($rows as $row) {
            if (!isset($row['parentId'])) {
                $parts[(string) $row['identifier']] ??= [];
                $total += $row['price']->getTotalPrice();

                continue;
            }
            $dish = (string) $rows[(string) $row['parentId']]['identifier'];
            $parts[$dish][] = $row['referencedId'];
            $this->assertSame($quantities[$dish] ?? 1, $row['quantity']);
        }

        $this->assertEquals(array_map(array_values(...), self::referenced($expected)), $parts);
        $this->assertEqualsWithDelta($cart->getPrice()->getTotalPrice(), $total, 0.001);
    }

    /**
     * @param array<string, array<string, string>> $dishes
     *
     * @return array<string, array<string, string>>
     */
    private static function referenced(array $dishes): array
    {
        return array_map(static fn (array $parts): array => array_map(md5(...), $parts), $dishes);
    }

    /**
     * What Shopware writes for the cart.
     *
     * @return array<string, mixed>
     */
    private function order(Cart $cart): array
    {
        $address = new CustomerAddressEntity();
        $address->assign(['id' => md5('address'), 'countryId' => md5('country'), 'firstName' => 'Max', 'lastName' => 'Muster', 'street' => 'Weg 1', 'zipcode' => '12345', 'city' => 'Musterstadt']);
        $customer = new CustomerEntity();
        $customer->assign(['id' => md5('customer'), 'email' => 'max@example.com', 'firstName' => 'Max', 'lastName' => 'Muster', 'customerNumber' => '1', 'activeBillingAddress' => $address]);
        $currency = new CurrencyEntity();
        $currency->assign(['id' => md5('currency'), 'factor' => 1.0]);
        $context = $this->context();
        $context->method('getCustomer')->willReturn($customer);
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        $orders = $this->createStub(EntityRepository::class);
        $written = [];
        $orders->method('create')->willReturnCallback(function (array $data) use (&$written): EntityWrittenContainerEvent {
            $written = $data;

            return $this->createStub(EntityWrittenContainerEvent::class);
        });

        $converter = $this->service(OrderConverter::class, ['eventDispatcher' => new EventDispatcher()]);
        $this->service(OrderPersister::class, ['orderRepository' => $orders, 'converter' => $converter])->persist($cart, $context);

        $this->assertCount(1, $written);

        return $written[0];
    }

    /**
     * A service of Shopware with stubs for what is not given; the arguments differ between the
     * supported Shopware versions.
     *
     * @template T of object
     *
     * @param class-string<T>       $class
     * @param array<string, object> $given
     *
     * @return T
     */
    private function service(string $class, array $given): object
    {
        $arguments = [];
        foreach (new \ReflectionMethod($class, '__construct')->getParameters() as $parameter) {
            $type = $parameter->getType();
            \assert($type instanceof \ReflectionNamedType);
            /** @var class-string $name */
            $name = $type->getName();
            $arguments[] = $given[$parameter->getName()] ?? $this->createStub($name);
        }

        return new $class(...$arguments);
    }
}
