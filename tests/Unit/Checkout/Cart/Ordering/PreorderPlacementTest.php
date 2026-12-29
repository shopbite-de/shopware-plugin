<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Ordering;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\BusinessHourEntity;
use ShopBite\Checkout\Cart\Ordering\OrderingClosedError;
use ShopBite\Checkout\Cart\Ordering\OrderingWindow;
use ShopBite\Checkout\Cart\Ordering\OrderingWindowValidator;
use ShopBite\Checkout\Cart\Ordering\Preorder;
use ShopBite\Checkout\Cart\Ordering\PreorderSubscriber;
use ShopBite\Checkout\Cart\Ordering\Wish;
use ShopBite\Checkout\Cart\Ordering\WishDecision;
use ShopBite\Checkout\Cart\Ordering\WishedMoments;
use ShopBite\Fulfillment\MinuteDeliveryTimes;
use ShopBite\Fulfillment\ShippingMethodFulfillment;
use ShopBite\Fulfillment\ShippingMethodLeadTimes;
use ShopBite\Holiday\HolidayCollection;
use ShopBite\Settings\RestaurantSettings;
use ShopBite\Tests\Unit\Fulfillment\ShippingMethodFulfillmentTest;
use ShopBite\Time\IsoInstant;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\Exception\InvalidCartException;
use Shopware\Core\Checkout\Cart\Extension\CheckoutPlaceOrderExtension;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\CartConvertedEvent;
use Shopware\Core\Checkout\Cart\Order\IdStruct;
use Shopware\Core\Checkout\Cart\Order\OrderConversionContext;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\Order\OrderPlaceResult;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\ContextSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The way of a wished moment from the order request to the stored order, with Shopware's own
 * extension and event in the order in which CartOrderRoute uses them.
 */
#[CoversClass(PreorderSubscriber::class)]
#[CoversClass(WishedMoments::class)]
#[CoversClass(Wish::class)]
#[CoversClass(OrderingWindowValidator::class)]
#[CoversClass(IsoInstant::class)]
#[UsesClass(OrderingWindow::class)]
#[UsesClass(OrderingClosedError::class)]
#[UsesClass(Preorder::class)]
#[UsesClass(WishDecision::class)]
#[UsesClass(RestaurantSettings::class)]
#[UsesClass(ShippingMethodFulfillment::class)]
#[UsesClass(ShippingMethodLeadTimes::class)]
#[AllowMockObjectsWithoutExpectations]
class PreorderPlacementTest extends TestCase
{
    private const string CHANNEL = '0190000000007000800000000000b001';

    /** The next day, Thursday 2026-11-19, 17:00 to 22:00 */
    private const string TOMORROW = '2026-11-19T18:30:00+01:00';

    private const array CONVERTED = [
        'id' => 'order',
        'deliveries' => [
            ['id' => 'a', 'shippingDateEarliest' => '2026-11-18 16:00:00.000', 'shippingDateLatest' => '2026-11-19 16:00:00.000'],
            ['id' => 'b', 'shippingDateEarliest' => '2026-11-18 16:00:00.000', 'shippingDateLatest' => '2026-11-19 16:00:00.000'],
        ],
    ];

    /** @var array<string, mixed> */
    private array $config = [RestaurantSettings::PREORDER_DAYS => 1];

    private EventDispatcher $dispatcher;

    private OrderingWindowValidator $validator;

    private WishedMoments $wishes;

    private MockClock $clock;

    /** @var list<Cart> every cart the check has seen */
    private array $checked = [];

    protected function setUp(): void
    {
        $systemConfig = $this->createStub(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(fn (string $key): mixed => $this->config[$key] ?? null);
        // Wednesday 12:00 in Berlin, a closed hour
        $this->clock = new MockClock('2026-11-18T11:00:00+00:00');
        $this->wishes = new WishedMoments();
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber(new PreorderSubscriber($this->wishes));
        $this->validator = new OrderingWindowValidator(
            new RestaurantSettings($systemConfig, $this->clock),
            new ShippingMethodLeadTimes($this->createStub(EntityRepository::class), $this->createStub(EntityRepository::class), $this->createStub(Connection::class), new MinuteDeliveryTimes($this->createStub(Connection::class))),
            $this->repository(new BusinessHourCollection([$this->hour(4, '17:00', '22:00')])),
            $this->repository(new HolidayCollection()),
            $this->wishes,
            $this->clock,
        );
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function leadTimes(): iterable
    {
        yield 'delivery' => [45, '2026-11-19T16:45:00+01:00'];
        yield 'pickup' => [15, '2026-11-19T17:15:00+01:00'];
    }

    #[DataProvider('leadTimes')]
    public function testOrderForALaterDayGetsFieldsAndDeliveryDay(int $leadTime, string $printAt): void
    {
        $order = $this->place($this->context(leadTime: $leadTime), ['shopbiteWishedAt' => self::TOMORROW]);

        static::assertSame(['shopbite_wished_at' => self::TOMORROW, 'shopbite_print_at' => $printAt], $order['customFields']);
        foreach ($order['deliveries'] as $delivery) {
            static::assertSame(['2026-11-19 16:00:00.000', '2026-11-19 16:00:00.000'], [$delivery['shippingDateEarliest'], $delivery['shippingDateLatest']]);
        }
    }

    public function testWithoutAWishedMomentNowIsCheckedAndNothingIsWritten(): void
    {
        static::assertSame(OrderingWindow::CLOSED, $this->refusal($this->context(), []));
        static::assertSame(OrderingWindow::CLOSED, $this->refusal($this->context(), ['shopbiteWishedAt' => null]));

        $this->clock->modify('2026-11-19T17:00:00+00:00');
        static::assertSame(self::CONVERTED, $this->place($this->context(), []));
    }

    public function testWishedMomentOfTodayWritesNothing(): void
    {
        $this->clock->modify('2026-11-19T08:00:00+00:00');

        static::assertSame(self::CONVERTED, $this->place($this->context(), ['shopbiteWishedAt' => self::TOMORROW]));
    }

    public function testLaterDaysAreOffByDefault(): void
    {
        $this->config = [];

        static::assertSame(OrderingWindow::WISH_TOO_FAR, $this->refusal($this->context(), ['shopbiteWishedAt' => self::TOMORROW]));
    }

    public function testPauseRefusesOrdersForLaterDaysToo(): void
    {
        $this->config[RestaurantSettings::ORDERING_OPEN] = false;
        static::assertSame(OrderingWindow::PAUSED, $this->refusal($this->context(), ['shopbiteWishedAt' => self::TOMORROW]));
        static::assertSame(OrderingWindow::PAUSED, $this->refusal($this->context(), ['shopbiteWishedAt' => 'tomorrow']));

        $this->config[RestaurantSettings::ORDERING_OPEN] = true;
        $this->config[RestaurantSettings::ORDERING_PAUSED_UNTIL] = '2026-11-18T18:00:00+00:00';
        static::assertSame(OrderingWindow::PAUSED, $this->refusal($this->context(), ['shopbiteWishedAt' => self::TOMORROW]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadable(): iterable
    {
        yield 'without an offset' => ['2026-11-19T18:30:00'];
        yield 'words PHP reads' => ['tomorrow 18:30'];
        yield 'empty' => [''];
        yield 'date' => ['2026-11-19'];
        yield 'day that does not exist' => ['2026-11-31T18:30:00+01:00'];
        yield 'hour 24' => ['2026-11-19T24:00:00+01:00'];
        yield 'line break at the end' => [self::TOMORROW . "\n"];
        yield 'time zone by name' => ['2026-11-19T18:30:00 Europe/Berlin'];
        yield 'long text' => [str_repeat('9', 100000)];
        yield 'list' => [[self::TOMORROW]];
        yield 'object' => [['date' => self::TOMORROW]];
        yield 'empty list' => [[]];
        yield 'timestamp' => [1795109400];
        yield 'float' => [1.5];
        yield 'true' => [true];
        yield 'false' => [false];
    }

    #[DataProvider('unreadable')]
    public function testUnreadableMomentIsRefusedAndNeverTakenAsNow(mixed $sent): void
    {
        static::assertSame(OrderingWindow::WISH_UNREADABLE, $this->refusal($this->context(), ['shopbiteWishedAt' => $sent]));

        // also while an order for now would go through
        $this->clock->modify('2026-11-19T17:00:00+00:00');
        static::assertSame(OrderingWindow::WISH_UNREADABLE, $this->refusal($this->context(), ['shopbiteWishedAt' => $sent]));
    }

    public function testMomentIsGoneWithItsOrder(): void
    {
        $context = $this->context();
        $this->place($context, ['shopbiteWishedAt' => self::TOMORROW]);
        static::assertNull($this->wishes->of($context));

        static::assertSame(OrderingWindow::CLOSED, $this->check(new Cart('token'), $context));
        static::assertSame(OrderingWindow::CLOSED, $this->refusal($context, []));
    }

    public function testMomentOfARefusedOrderIsGoneToo(): void
    {
        $context = $this->context();
        static::assertSame(OrderingWindow::WISH_CLOSED, $this->refusal($context, ['shopbiteWishedAt' => '2026-11-19T23:00:00+01:00']));
        static::assertNull($this->wishes->of($context));
        static::assertSame(OrderingWindow::CLOSED, $this->check(new Cart('token'), $context));

        // an order that failed for another reason after the check, tried again without a moment
        $this->clock->modify('2026-11-18T11:00:00+00:00');
        try {
            $this->place($context, ['shopbiteWishedAt' => self::TOMORROW], static fn () => throw new \RuntimeException('payment'));
            static::fail('The order was placed.');
        } catch (\RuntimeException $exception) {
            static::assertSame('payment', $exception->getMessage());
        }
        $this->clock->modify('2026-11-19T17:00:00+00:00');
        static::assertSame(self::CONVERTED, $this->place($context, []));
    }

    public function testMomentIsNotSeenByAnotherContextWithTheSameToken(): void
    {
        [$context, $other] = [$this->context(), $this->context()];

        $this->place($context, ['shopbiteWishedAt' => self::TOMORROW], function () use ($other): void {
            static::assertNull($this->wishes->of($other));
            static::assertSame(OrderingWindow::CLOSED, $this->check(new Cart('token'), $other));
            static::assertSame(self::CONVERTED, $this->convert(new Cart('token'), $other, self::CONVERTED));
        });
    }

    public function testMomentEndsWithItsContext(): void
    {
        // no test double, PHPUnit would keep it
        $context = new \ReflectionClass(SalesChannelContext::class)->newInstanceWithoutConstructor();
        $this->wishes->remember($context, self::TOMORROW);
        $wish = \WeakReference::create($this->wishes->of($context) ?? new \stdClass());
        static::assertNotNull($wish->get());

        unset($context);
        gc_collect_cycles();

        static::assertNull($wish->get());
    }

    public function testCartAndContextHoldNothingOfTheMoment(): void
    {
        $context = $this->context();
        $context->expects($this->never())->method('addExtension');
        $this->place($context, ['shopbiteWishedAt' => self::TOMORROW]);
        $this->refusal($context, ['shopbiteWishedAt' => '2026-11-19T23:00:00+01:00']);

        static::assertCount(4, $this->checked);
        foreach ($this->checked as $cart) {
            static::assertStringNotContainsString('2026-11-19', serialize($cart));
            static::assertCount(0, $cart->getErrors()->getPersistent());
        }
    }

    public function testFieldsFromAnyOtherSourceAreRemoved(): void
    {
        $this->clock->modify('2026-11-19T17:00:00+00:00');
        $forged = ['shopbite_wished_at' => '2027-01-01T18:00:00+01:00', 'shopbite_print_at' => '2027-01-01T18:00:00+01:00', 'other' => 1];

        $order = $this->place($this->context(), ['customFields' => $forged], converted: ['customFields' => $forged] + self::CONVERTED);
        static::assertSame(['other' => 1], $order['customFields']);
        static::assertSame(self::CONVERTED['deliveries'], $order['deliveries']);

        $this->clock->modify('2026-11-18T11:00:00+00:00');
        $order = $this->place($this->context(), ['shopbiteWishedAt' => self::TOMORROW], converted: ['customFields' => $forged] + self::CONVERTED);
        static::assertSame(['other' => 1, 'shopbite_wished_at' => self::TOMORROW, 'shopbite_print_at' => '2026-11-19T17:00:00+01:00'], $order['customFields']);
    }

    public function testEditedOrderKeepsItsFields(): void
    {
        $stored = ['customFields' => ['shopbite_wished_at' => self::TOMORROW]] + self::CONVERTED;
        $cart = new Cart('token');
        $cart->addExtension(OrderConverter::ORIGINAL_ID, new IdStruct('order'));

        static::assertSame($stored, $this->convert($cart, $this->context(), $stored));
    }

    public function testOrderOfTheAdministrationIsNeitherCheckedNorMarked(): void
    {
        static::assertSame(self::CONVERTED, $this->place($this->context(new AdminApiSource(null)), ['shopbiteWishedAt' => self::TOMORROW]));
    }

    /**
     * What CartOrderRoute does: the extension around the calculation, the persister and the
     * conversion to an order.
     *
     * @param array<string, mixed> $request
     * @param array<string, mixed> $converted
     *
     * @return array<mixed>
     */
    private function place(SalesChannelContext $context, array $request, ?\Closure $afterTheCheck = null, array $converted = self::CONVERTED): array
    {
        $order = [];
        $cart = new Cart('token');
        // the request loads the cart, checked for now
        $this->check($cart, $context);
        new ExtensionDispatcher($this->dispatcher)->publish(
            CheckoutPlaceOrderExtension::NAME,
            new CheckoutPlaceOrderExtension($cart, $context, new RequestDataBag($request)),
            function (Cart $cart, SalesChannelContext $context, RequestDataBag $data) use (&$order, $converted, $afterTheCheck): OrderPlaceResult {
                $calculated = new Cart('token');
                $this->check($calculated, $context);
                // Shopware's checkout gateway answers with the errors of the cart as it was loaded
                $calculated->addErrors(...array_values($cart->getErrors()->getElements()));
                array_push($this->checked, $cart, $calculated);
                if ($calculated->getErrors()->blockOrder()) {
                    throw CartException::invalidCart($calculated->getErrors());
                }
                $afterTheCheck?->__invoke();
                $order = $this->convert($calculated, $context, $converted);

                return new OrderPlaceResult('order');
            },
        );

        return $order;
    }

    /**
     * @param array<string, mixed> $request
     */
    private function refusal(SalesChannelContext $context, array $request): string
    {
        try {
            $this->place($context, $request);
        } catch (InvalidCartException) {
            return implode(', ', $this->checked[\count($this->checked) - 1]->getErrors()->map(static fn (Error $error): string => $error->getMessageKey()));
        }

        static::fail('The order was placed.');
    }

    private function check(Cart $cart, SalesChannelContext $context): ?string
    {
        $cart->add(new LineItem('item', LineItem::PRODUCT_LINE_ITEM_TYPE, '0190000000007000800000000000c001'));
        $errors = new ErrorCollection();
        $this->validator->validate($cart, $errors, $context);
        $cart->addErrors(...array_values($errors->getElements()));

        return $errors->first()?->getMessageKey();
    }

    /**
     * @param array<string, mixed> $converted
     *
     * @return array<mixed>
     */
    private function convert(Cart $cart, SalesChannelContext $context, array $converted): array
    {
        return $this->dispatcher->dispatch(new CartConvertedEvent($cart, $converted, $context, new OrderConversionContext()))->getConvertedCart();
    }

    private function context(?ContextSource $source = null, int $leadTime = 30): SalesChannelContext&MockObject
    {
        $method = new ShippingMethodEntity();
        $method->setId('0190000000007000800000000000d001');
        $method->setTechnicalName('shipping_standard');
        $method->setDeliveryTime(ShippingMethodFulfillmentTest::deliveryTime('minute', $leadTime, $leadTime));
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(self::CHANNEL);
        $salesChannel->setNavigationCategoryId('211cf9b2d1725130a517bbadf753a43c');

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getToken')->willReturn('token');
        $context->method('getSalesChannelId')->willReturn(self::CHANNEL);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getContext')->willReturn(new Context($source ?? new SalesChannelApiSource(self::CHANNEL)));
        $context->method('getShippingMethod')->willReturn($method);

        return $context;
    }

    private function hour(int $dayOfWeek, string $opening, string $closing): BusinessHourEntity
    {
        $hour = new BusinessHourEntity();
        $hour->setId(bin2hex(random_bytes(16)));
        $hour->setDayOfWeek($dayOfWeek);
        $hour->setOpeningTime($opening);
        $hour->setClosingTime($closing);

        return $hour;
    }

    /**
     * @template T of \Shopware\Core\Framework\DataAbstractionLayer\EntityCollection
     *
     * @param T $collection
     *
     * @return EntityRepository<T>
     */
    private function repository(object $collection): EntityRepository
    {
        $result = $this->createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn($collection);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('search')->willReturn($result);

        return $repository;
    }
}
