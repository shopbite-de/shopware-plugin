<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Settings;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Config\SalesChannel\ShopBiteConfigRoute;
use ShopBite\Config\SalesChannel\ShopBiteConfigRouteResponse;
use ShopBite\Config\SalesChannel\ShopBiteConfigStruct;
use ShopBite\Fulfillment\MinuteDeliveryTimes;
use ShopBite\Fulfillment\ShippingMethodFulfillment;
use ShopBite\Fulfillment\ShippingMethodLeadTimes;
use ShopBite\Settings\Api\SettingsRoute;
use ShopBite\Settings\RestaurantSettings;
use ShopBite\Staff\BranchBinding;
use ShopBite\Tests\Unit\Fulfillment\ShippingMethodLeadTimesTest;
use ShopBite\Tests\Unit\Reservation\GuestDeskFixture;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * A pause with an end, through the settings route and the Store API config route on one
 * in-memory system configuration.
 */
#[CoversClass(RestaurantSettings::class)]
#[CoversClass(SettingsRoute::class)]
#[CoversClass(ShopBiteConfigRoute::class)]
#[UsesClass(BranchBinding::class)]
#[UsesClass(ShippingMethodLeadTimes::class)]
#[UsesClass(ShippingMethodFulfillment::class)]
#[UsesClass(ShopBiteConfigStruct::class)]
#[UsesClass(ShopBiteConfigRouteResponse::class)]
class TimedPauseTest extends TestCase
{
    use GuestDeskFixture;

    private const string CHANNEL = '0190000000007000800000000000b001';

    private const string OTHER_CHANNEL = '0190000000007000800000000000b002';

    private const string NAVIGATION = '211cf9b2d1725130a517bbadf753a43c';

    /** 18:00 in Berlin */
    private const string NOW = '2026-11-16T17:00:00+00:00';

    private const string TONIGHT = '2026-11-16T22:00:00+01:00';

    private const string TONIGHT_UTC = '2026-11-16T21:00:00+00:00';

    /** @var array<string, array<string, mixed>> values by sales channel ('' = global) and key */
    private array $config = ['' => [RestaurantSettings::ORDERING_OPEN => true]];

    private int $writes = 0;

    private MockClock $clock;

    private SettingsRoute $settingsRoute;

    private ShopBiteConfigRoute $configRoute;

    protected function setUp(): void
    {
        $this->clock = new MockClock(self::NOW);

        $systemConfig = $this->createStub(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(
            fn (string $key, ?string $channel = null): mixed => $this->config[$channel ?? ''][$key] ?? $this->config[''][$key] ?? null,
        );
        $write = function (array $values, ?string $channel = null): void {
            ++$this->writes;
            foreach ($values as $key => $value) {
                if ($value === null) {
                    unset($this->config[$channel ?? ''][$key]);
                } else {
                    $this->config[$channel ?? ''][$key] = $value;
                }
            }
        };
        $systemConfig->method('setMultiple')->willReturnCallback($write);
        $systemConfig->method('set')->willReturnCallback(
            static fn (string $key, mixed $value, ?string $channel = null) => $write([$key => $value], $channel),
        );

        $connection = $this->createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $writes): mixed => $writes($connection));
        $connection->method('fetchAllAssociative')->willReturnCallback(static fn (string $sql, array $params = []): array => $params === []
            ? [['id' => self::CHANNEL, 'navigation' => self::NAVIGATION], ['id' => self::OTHER_CHANNEL, 'navigation' => self::NAVIGATION]]
            : [['id' => bin2hex((string) $params['id']), 'navigation' => self::NAVIGATION]]);

        $shippingMethods = $this->createStub(EntityRepository::class);
        $shippingMethods->method('search')->willReturn(ShippingMethodLeadTimesTest::searchResult(new ShippingMethodCollection()));
        $leadTimes = new ShippingMethodLeadTimes($shippingMethods, $this->createStub(EntityRepository::class), $connection, new MinuteDeliveryTimes($connection));

        $settings = new RestaurantSettings($systemConfig, $this->clock);
        $this->settingsRoute = new SettingsRoute($settings, $connection, new BranchBinding($connection), $leadTimes);
        $this->configRoute = new ShopBiteConfigRoute($systemConfig, $leadTimes, $settings, $this->guestDesk(), $this->guestDevices());
    }

    public function testPauseClosesOnlyThisChannelAndEndsWithoutAWrite(): void
    {
        $response = $this->patch(['orderingPausedUntil' => self::TONIGHT]);

        static::assertSame(200, $response->getStatusCode());
        static::assertSame([false, self::TONIGHT_UTC], $this->state($response));
        static::assertSame([false, self::TONIGHT_UTC], $this->state($this->read()));
        static::assertFalse($this->checkoutEnabled(self::CHANNEL));

        static::assertSame([true, null], $this->state($this->read(self::OTHER_CHANNEL)));
        static::assertTrue($this->checkoutEnabled(self::OTHER_CHANNEL));
        $channels = $this->body($this->settingsRoute->list($this->admin()))['channels'];
        static::assertSame([self::TONIGHT_UTC, null], array_column($channels, 'orderingPausedUntil'));

        $this->clock->modify('2026-11-16T20:59:59+00:00');
        static::assertSame([false, self::TONIGHT_UTC], $this->state($this->read()));
        static::assertFalse($this->checkoutEnabled(self::CHANNEL));

        $this->clock->modify(self::TONIGHT_UTC);
        static::assertSame([true, null], $this->state($this->read()));
        static::assertTrue($this->checkoutEnabled(self::CHANNEL));
        static::assertSame(1, $this->writes);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('reopening')]
    public function testReopeningEndsThePauseAndRemovesTheTime(array $body): void
    {
        $this->patch(['orderingPausedUntil' => self::TONIGHT]);
        static::assertCount(1, $this->config[self::CHANNEL]);

        static::assertSame([true, null], $this->state($this->patch($body)));
        static::assertTrue($this->checkoutEnabled(self::CHANNEL));
        static::assertArrayNotHasKey('ShopBitePlugin.ordering.pausedUntil', $this->config[self::CHANNEL]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function reopening(): iterable
    {
        yield 'switch on (also what older backoffices send)' => [['orderingOpen' => true]];
        yield 'no time' => [['orderingPausedUntil' => null]];
        yield 'both' => [['orderingOpen' => true, 'orderingPausedUntil' => null]];
    }

    public function testPauseWithoutAnEndReplacesTheTimedOneAndStays(): void
    {
        $this->patch(['orderingPausedUntil' => self::TONIGHT]);

        static::assertSame([false, null], $this->state($this->patch(['orderingOpen' => false])));

        $this->clock->modify('+2 days');
        static::assertSame([false, null], $this->state($this->read()));
        static::assertFalse($this->checkoutEnabled(self::CHANNEL));

        static::assertSame([true, null], $this->state($this->patch(['orderingOpen' => true])));
    }

    public function testATimeDoesNotTouchAPauseWithoutAnEnd(): void
    {
        $this->patch(['orderingOpen' => false]);

        static::assertSame(409, $this->patch(['orderingPausedUntil' => self::TONIGHT])->getStatusCode());
        static::assertSame([false, null], $this->state($this->patch(['orderingPausedUntil' => null])));

        $this->clock->modify('+2 days');
        static::assertFalse($this->checkoutEnabled(self::CHANNEL));
    }

    public function testSwitchedOffInTheAdministrationDuringATimedPauseStaysClosed(): void
    {
        $this->patch(['orderingPausedUntil' => self::TONIGHT]);
        $this->config[self::CHANNEL][RestaurantSettings::ORDERING_OPEN] = false;

        static::assertSame([false, null], $this->state($this->read()));

        $this->clock->modify('+2 days');
        static::assertFalse($this->checkoutEnabled(self::CHANNEL));
    }

    public function testANewTimeReplacesTheOldOne(): void
    {
        $this->patch(['orderingPausedUntil' => self::TONIGHT]);

        static::assertSame([false, '2026-11-16T18:00:00+00:00'], $this->state($this->patch(['orderingPausedUntil' => '2026-11-16T18:00:00.000Z'])));
    }

    #[DataProvider('unreadableTimes')]
    public function testAnUnreadableStoredTimeDoesNotClose(mixed $stored): void
    {
        $this->config[self::CHANNEL][RestaurantSettings::ORDERING_PAUSED_UNTIL] = $stored;

        static::assertSame([true, null], $this->state($this->read()));
        static::assertTrue($this->checkoutEnabled(self::CHANNEL));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableTimes(): iterable
    {
        yield 'empty' => [''];
        yield 'words' => ['tomorrow'];
        yield 'without offset' => ['2026-11-16T22:00:00'];
        yield 'number' => [1794862800];
        yield 'array' => [['2026-11-16T22:00:00+01:00']];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedBodies')]
    public function testRefusedTimesSayWhyAndWriteNothing(array $body, string $message): void
    {
        $response = $this->patch($body);

        static::assertSame(400, $response->getStatusCode());
        static::assertStringContainsString($message, $this->body($response)['errors'][0]['detail']);
        static::assertSame(0, $this->writes);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedBodies(): iterable
    {
        yield 'without offset' => [['orderingPausedUntil' => '2026-11-16T22:00:00'], 'needs an offset'];
        yield 'past' => [['orderingPausedUntil' => '2026-11-16T17:59:59+01:00'], 'must be in the future'];
        yield 'now' => [['orderingPausedUntil' => self::NOW], 'must be in the future'];
        yield 'more than 36 hours ahead' => [['orderingPausedUntil' => '2026-11-18T05:00:01Z'], 'at most 36 hours'];
        yield 'words' => [['orderingPausedUntil' => 'tomorrow'], 'ISO 8601'];
        yield 'empty' => [['orderingPausedUntil' => ''], 'ISO 8601'];
        yield 'date only' => [['orderingPausedUntil' => '2026-11-17'], 'ISO 8601'];
        yield 'day that does not exist' => [['orderingPausedUntil' => '2026-11-31T10:00:00Z'], 'ISO 8601'];
        yield 'number' => [['orderingPausedUntil' => 1794862800], 'ISO 8601'];
        yield 'boolean' => [['orderingPausedUntil' => true], 'ISO 8601'];
        yield 'with switch off' => [['orderingOpen' => false, 'orderingPausedUntil' => self::TONIGHT], 'cannot be combined'];
        yield 'with switch on' => [['orderingOpen' => true, 'orderingPausedUntil' => self::TONIGHT], 'cannot be combined'];
    }

    public function testExactly36HoursAheadIsAccepted(): void
    {
        static::assertSame([false, '2026-11-18T05:00:00+00:00'], $this->state($this->patch(['orderingPausedUntil' => '2026-11-18T05:00:00Z'])));
    }

    #[TestWith(['2026-10-24T20:00:00', '2026-10-26T07:00:00+01:00', '2026-10-26T07:00:01+01:00'])]
    #[TestWith(['2027-03-27T20:00:00', '2027-03-29T09:00:00+02:00', '2027-03-29T09:00:01+02:00'])]
    public function test36HoursAreElapsedTimeOverAClockChange(string $now, string $last, string $tooFar): void
    {
        $settings = new RestaurantSettings($this->createStub(SystemConfigService::class), new MockClock($now, 'Europe/Berlin'));

        static::assertIsArray($settings->changesFrom(['orderingPausedUntil' => $last]));
        static::assertIsString($settings->changesFrom(['orderingPausedUntil' => $tooFar]));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function patch(array $body): JsonResponse
    {
        return $this->settingsRoute->update(self::CHANNEL, new Request(request: $body), $this->admin());
    }

    private function read(string $channel = self::CHANNEL): JsonResponse
    {
        return $this->settingsRoute->read($channel, $this->admin());
    }

    /**
     * @return array{mixed, mixed} orderingOpen, orderingPausedUntil
     */
    private function state(JsonResponse $response): array
    {
        $body = $this->body($response);

        return [$body['orderingOpen'] ?? 'missing', \array_key_exists('orderingPausedUntil', $body) ? $body['orderingPausedUntil'] : 'missing'];
    }

    /**
     * @return array<string, mixed>
     */
    private function body(JsonResponse $response): array
    {
        $body = json_decode((string) $response->getContent(), true);
        static::assertIsArray($body);

        return $body;
    }

    private function checkoutEnabled(string $channel): bool
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setNavigationCategoryId(self::NAVIGATION);
        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn($channel);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        return $this->configRoute->load($context)->getObject()->isCheckoutEnabled;
    }

    private function admin(): Context
    {
        $source = new AdminApiSource(null);
        $source->setIsAdmin(true);

        return new Context($source);
    }
}
