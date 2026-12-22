<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea\SalesChannel;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\DeliveryArea\DeliveryAreaCollection;
use ShopBite\DeliveryArea\DeliveryAreaEntity;
use ShopBite\DeliveryArea\DeliveryAreaMatcher;
use ShopBite\DeliveryArea\DeliveryAreas;
use ShopBite\DeliveryArea\SalesChannel\DeliveryAreaRoute;
use ShopBite\DeliveryArea\SalesChannel\DeliveryAreaRouteResponse;
use ShopBite\DeliveryArea\SalesChannel\DeliveryAreaStruct;
use ShopBite\Tests\Unit\DeliveryArea\DeliveryAreaFixtures;
use ShopBite\Tests\Unit\DeliveryArea\DeliveryAreaMatcherTest;
use Shopware\Core\Framework\Routing\RoutingException;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(DeliveryAreaRoute::class)]
#[CoversClass(DeliveryAreaRouteResponse::class)]
#[CoversClass(DeliveryAreaStruct::class)]
#[UsesClass(DeliveryAreas::class)]
#[UsesClass(DeliveryAreaMatcher::class)]
#[UsesClass(DeliveryAreaEntity::class)]
#[UsesClass(DeliveryAreaCollection::class)]
#[AllowMockObjectsWithoutExpectations]
class DeliveryAreaRouteTest extends TestCase
{
    use DeliveryAreaFixtures;

    protected function setUp(): void
    {
        $this->areas = [
            DeliveryAreaMatcherTest::area('town', [['12345', null]], 10.0, 2.0),
            DeliveryAreaMatcherTest::area('village', [['12346', 'Müsterdorf']], 20.0, 4.0),
        ];
    }

    public function testServedAddressWithMinimumAndFee(): void
    {
        $answer = $this->load(['postalCode' => '12 346', 'locality' => 'musterdorf']);

        $this->assertTrue($answer->enabled);
        $this->assertTrue($answer->served);
        $this->assertFalse($answer->localityRequired);
        $this->assertSame('village', $answer->area['id'] ?? null);
        $this->assertSame([20.0, 4.0], [$answer->area['minimumOrderValue'] ?? null, $answer->area['deliveryFee'] ?? null]);
        $this->assertSame('shopbite_delivery_area_check', $answer->getApiAlias());
    }

    public function testAddressOutsideEveryArea(): void
    {
        $answer = $this->load(['postalCode' => '99999', 'locality' => 'Musterstadt']);

        $this->assertSame([true, false, false, null], [$answer->enabled, $answer->served, $answer->localityRequired, $answer->area]);
        $this->assertFalse($this->load(['postalCode' => '12345', 'countryId' => self::ABROAD])->served);
    }

    public function testPostalCodeAloneAsksForTheLocalityWhereItDecides(): void
    {
        $this->assertTrue($this->load(['postalCode' => '12346'])->localityRequired);
        $this->assertFalse($this->load(['postalCode' => '12346'])->served);
        $this->assertFalse($this->load(['postalCode' => '12346', 'countryId' => self::ABROAD])->localityRequired);
        $this->assertFalse($this->load(['postalCode' => '12345'])->localityRequired);
        $this->assertTrue($this->load(['postalCode' => '12345'])->served);
    }

    public function testEverythingIsServedWithoutAreasInEffect(): void
    {
        $this->enabled = false;
        $off = $this->load(['postalCode' => '99999']);
        $this->assertSame([false, true, false, null], [$off->enabled, $off->served, $off->localityRequired, $off->area]);

        $this->enabled = true;
        $this->areas = [];
        $none = $this->load(['postalCode' => '99999']);
        $this->assertSame([false, true, false, null], [$none->enabled, $none->served, $none->localityRequired, $none->area]);
    }

    public function testParametersOfAGetRequest(): void
    {
        $request = new Request(['postalCode' => '12345']);

        $this->assertTrue(new DeliveryAreaRoute($this->deliveryAreas())->load($request, $this->context())->getObject()->served);
    }

    public function testPostalCodeIsRequired(): void
    {
        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage('postalCode');

        $this->load(['postalCode' => ['12345']]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function load(array $body): DeliveryAreaStruct
    {
        $request = new Request(request: $body);
        $request->setMethod(Request::METHOD_POST);

        return new DeliveryAreaRoute($this->deliveryAreas())->load($request, $this->context())->getObject();
    }
}
