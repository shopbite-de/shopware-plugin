<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\DeliveryArea\DeliveryAreaCollection;
use ShopBite\DeliveryArea\DeliveryAreaEntity;
use ShopBite\DeliveryArea\DeliveryAreaMatcher;
use ShopBite\DeliveryArea\DeliveryAreas;
use ShopBite\DeliveryArea\DeliveryDestination;
use ShopBite\Fulfillment\ShippingMethodFulfillment;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

#[CoversClass(DeliveryAreas::class)]
#[CoversClass(DeliveryAreaEntity::class)]
#[CoversClass(DeliveryAreaCollection::class)]
#[CoversClass(DeliveryDestination::class)]
#[UsesClass(DeliveryAreaMatcher::class)]
#[UsesClass(ShippingMethodFulfillment::class)]
#[AllowMockObjectsWithoutExpectations]
class DeliveryAreasTest extends TestCase
{
    use DeliveryAreaFixtures;

    #[TestWith([null])]
    #[TestWith([false])]
    #[TestWith(['0'])]
    #[TestWith([['x']])]
    public function testSwitchIsOffUnlessSetAndThenNeedsNoQuery(mixed $value): void
    {
        $this->enabled = $value;
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]])];

        $this->assertCount(0, $this->deliveryAreas()->active($this->context()));
        $this->assertSame([], $this->searches);
    }

    public function testAreaWithoutUsablePostalCodesDoesNotPutTheFeatureIntoEffect(): void
    {
        $this->areas = [DeliveryAreaMatcherTest::area('empty', []), DeliveryAreaMatcherTest::area('odd', [['12345', '-']])];
        $this->assertCount(0, $this->deliveryAreas()->active($this->context()));

        $this->areas[] = DeliveryAreaMatcherTest::area('a', [['12345', null]]);
        $this->assertSame(['a'], array_values($this->deliveryAreas()->active($this->context())->map(static fn (DeliveryAreaEntity $area): string => $area->getId())));
    }

    public function testActiveAreasOfTheChannelInDisplayOrder(): void
    {
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]])];

        $this->assertCount(1, $this->deliveryAreas()->active($this->context()));

        $this->assertEquals([new EqualsFilter('salesChannelId', self::CHANNEL), new EqualsFilter('active', true)], $this->searches[0]->getFilters());
        $this->assertSame(['position', 'name', 'id'], array_map(static fn ($sorting): string => $sorting->getField(), $this->searches[0]->getSorting()));
    }

    public function testDestinationWithItsAreaLoadsTheAreasOncePerCalculation(): void
    {
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]])];
        $areas = $this->deliveryAreas();
        $data = new CartDataCollection();

        $inside = $areas->destination($this->delivery($this->location(' 12345 ')), $data, $this->context());
        $outside = $areas->destination($this->delivery($this->location('99999')), $data, $this->context());

        $this->assertSame('a', $inside?->area?->getId());
        $this->assertSame(['12345', 'Musterstadt'], [$inside?->postalCode, $inside?->locality]);
        $this->assertNotNull($outside);
        $this->assertNull($outside->area);
        $this->assertCount(1, $this->searches);
    }

    public function testSamePostalCodeAbroadIsOutside(): void
    {
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]])];

        $destination = $this->deliveryAreas()->destination($this->delivery($this->location('12345', countryId: self::ABROAD)), new CartDataCollection(), $this->context());

        $this->assertNotNull($destination);
        $this->assertNull($destination->area);
    }

    public function testAddressWithoutPostalCodeIsOutside(): void
    {
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]])];

        $destination = $this->deliveryAreas()->destination($this->delivery($this->location(null)), new CartDataCollection(), $this->context());

        $this->assertNotNull($destination);
        $this->assertNull($destination->area);
    }

    public function testAreasDoNotApplyToPickupWithoutAddressAndWithoutActiveArea(): void
    {
        $this->areas = [DeliveryAreaMatcherTest::area('a', [['12345', null]])];

        $this->assertNull($this->deliveryAreas()->destination($this->delivery($this->location('99999'), 'pickup'), new CartDataCollection(), $this->context()));
        $this->assertNull($this->deliveryAreas()->destination($this->delivery($this->locationWithoutAddress()), new CartDataCollection(), $this->context()));

        $this->areas = [];
        $this->assertNull($this->deliveryAreas()->destination($this->delivery($this->location('99999')), new CartDataCollection(), $this->context()));
    }

    public function testPresentedAmountsAreInTheCurrencyOfTheContextAndNeverNegative(): void
    {
        $area = DeliveryAreaMatcherTest::area('a', [['12345', null], ['12346', 'Müsterdorf']], 15.0, 2.5);

        $this->assertSame([
            'id' => 'a',
            'name' => 'Area a',
            'postalCodes' => [['postalCode' => '12345', 'locality' => null], ['postalCode' => '12346', 'locality' => 'Müsterdorf']],
            'minimumOrderValue' => 18.0,
            'deliveryFee' => 3.0,
        ], DeliveryAreas::present($area, $this->context(currencyFactor: 1.2)));

        $negative = DeliveryAreaMatcherTest::area('n', [], -1.0, -2.0);
        $this->assertSame([0.0, 0.0], [$negative->getMinimumOrderValue(), $negative->getDeliveryFee()]);
    }
}
