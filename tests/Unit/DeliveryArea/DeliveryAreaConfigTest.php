<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Config\SalesChannel\ShopBiteConfigRoute;
use ShopBite\Config\SalesChannel\ShopBiteConfigStruct;
use ShopBite\DeliveryArea\DeliveryAreaCollection;
use ShopBite\DeliveryArea\DeliveryAreaEntity;
use ShopBite\DeliveryArea\DeliveryAreas;
use ShopBite\Fulfillment\MinuteDeliveryTimes;
use ShopBite\Fulfillment\ShippingMethodLeadTimes;
use ShopBite\Settings\RestaurantSettings;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SystemConfig\SystemConfigService;

#[CoversClass(ShopBiteConfigRoute::class)]
#[CoversClass(ShopBiteConfigStruct::class)]
#[UsesClass(DeliveryAreas::class)]
#[UsesClass(DeliveryAreaEntity::class)]
#[UsesClass(DeliveryAreaCollection::class)]
#[UsesClass(MinuteDeliveryTimes::class)]
#[UsesClass(ShippingMethodLeadTimes::class)]
#[UsesClass(RestaurantSettings::class)]
#[AllowMockObjectsWithoutExpectations]
class DeliveryAreaConfigTest extends TestCase
{
    use DeliveryAreaFixtures;

    public function testConfigRouteNamesTheAreasInEffect(): void
    {
        $area = DeliveryAreaMatcherTest::area('a', [['12345', null]], 15.0, 2.5);
        $this->areas = [$area];

        $this->assertSame(['enabled' => true, 'areas' => [DeliveryAreas::present($area, $this->context())]], $this->config()->deliveryAreas);
    }

    public function testConfigRouteSaysOffWithoutTheSwitchOrAnActiveArea(): void
    {
        $this->assertSame(['enabled' => false, 'areas' => []], $this->config()->deliveryAreas);

        $this->enabled = false;
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]])];
        $this->assertSame(['enabled' => false, 'areas' => []], $this->config()->deliveryAreas);
    }

    private function config(): ShopBiteConfigStruct
    {
        $systemConfig = $this->createStub(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(static fn (string $key): ?bool => $key === RestaurantSettings::ORDERING_OPEN ? true : null);
        $result = $this->createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ShippingMethodCollection());
        $methods = $this->createStub(EntityRepository::class);
        $methods->method('search')->willReturn($result);
        $connection = $this->createStub(Connection::class);
        $context = $this->context();
        $context->getSalesChannel()->setNavigationCategoryId('211cf9b2d1725130a517bbadf753a43c');

        return new ShopBiteConfigRoute(
            $systemConfig,
            new ShippingMethodLeadTimes($methods, $this->createStub(EntityRepository::class), $connection, new MinuteDeliveryTimes($connection)),
            $this->deliveryAreas(),
        )->load($context)->getObject();
    }
}
