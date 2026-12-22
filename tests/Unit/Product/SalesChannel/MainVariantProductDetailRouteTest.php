<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Product\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Product\SalesChannel\MainVariantProductDetailRoute;
use ShopBite\Product\SalesChannel\MainVariantStruct;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\DataAbstractionLayer\VariantListingConfig;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SalesChannel\Detail\AbstractProductDetailRoute;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductDetailRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilter;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(MainVariantProductDetailRoute::class)]
#[CoversClass(MainVariantStruct::class)]
class MainVariantProductDetailRouteTest extends TestCase
{
    private const string PARENT_ID = '0190a1b2c3d4e5f60718293a4b5c6d7e';
    private const string VARIANT_ID = '0190a1b2c3d4e5f60718293a4b5c6d7f';
    private const string MAIN_ID = '0190a1b2c3d4e5f60718293a4b5c6d80';
    private const string SALES_CHANNEL_ID = '0190a1b2c3d4e5f60718293a4b5c6d81';

    public function testMainVariantInTheAnswerIsNamedWithoutAQuery(): void
    {
        $product = $this->variant(self::MAIN_ID, self::MAIN_ID);

        $this->load($product, $this->repositoryWithoutQuery());

        $this->assertMainVariant(self::MAIN_ID, $product);
    }

    public function testAnswerForAnotherVariantNamesTheMainVariant(): void
    {
        $product = $this->variant(self::VARIANT_ID, self::MAIN_ID);

        $criteria = $this->load($product, $this->repositoryFinding(self::MAIN_ID));

        $this->assertMainVariant(self::MAIN_ID, $product);
        $this->assertInstanceOf(Criteria::class, $criteria);
        $this->assertSame([self::MAIN_ID], $criteria->getIds());
        $this->assertEquals([
            new EqualsFilter('product.parentId', self::PARENT_ID),
            new ProductAvailableFilter(self::SALES_CHANNEL_ID, ProductVisibilityDefinition::VISIBILITY_LINK),
        ], $criteria->getFilters());
    }

    public function testUnavailableMainVariantIsNotNamed(): void
    {
        $product = $this->variant(self::VARIANT_ID, self::MAIN_ID);

        $this->load($product, $this->repositoryFinding(null));

        $this->assertMainVariant(null, $product);
    }

    public function testSoldOutMainVariantIsNotAvailableWhenTheShopHidesSoldOutProducts(): void
    {
        $product = $this->variant(self::VARIANT_ID, self::MAIN_ID);

        $criteria = $this->load($product, $this->repositoryFinding(null), hideCloseout: true);

        $this->assertInstanceOf(Criteria::class, $criteria);
        $this->assertContainsEquals(new ProductCloseoutFilter(), $criteria->getFilters());
    }

    public function testNoMainVariantIsNullWithoutAQuery(): void
    {
        $withoutConfig = $this->variant(self::VARIANT_ID, null);
        $withoutConfig->setVariantListingConfig(null);

        foreach ([$this->variant(self::VARIANT_ID, null), $withoutConfig] as $product) {
            $this->load($product, $this->repositoryWithoutQuery());

            $this->assertMainVariant(null, $product);
        }
    }

    public function testParentInTheAnswerNamesTheMainVariant(): void
    {
        $product = $this->product(self::PARENT_ID);
        $product->setChildCount(2);
        $product->setVariantListingConfig(new VariantListingConfig(true, self::MAIN_ID, null));

        $criteria = $this->load($product, $this->repositoryFinding(self::MAIN_ID));

        $this->assertMainVariant(self::MAIN_ID, $product);
        $this->assertContainsEquals(new EqualsFilter('product.parentId', self::PARENT_ID), $criteria?->getFilters() ?? []);
    }

    public function testProductWithoutVariantsHasNoExtension(): void
    {
        $product = $this->product(self::PARENT_ID);
        $product->setChildCount(0);

        $this->load($product, $this->repositoryWithoutQuery());

        $this->assertFalse($product->hasExtension('shopbiteMainVariant'));
    }

    private ?Criteria $searched = null;

    /**
     * @return Criteria|null the criteria of the lookup of the main variant
     */
    private function load(SalesChannelProductEntity $product, SalesChannelRepository $repository, bool $hideCloseout = false): ?Criteria
    {
        $request = new Request();
        $criteria = new Criteria();
        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);
        $response = new ProductDetailRouteResponse($product, null);

        $inner = $this->createMock(AbstractProductDetailRoute::class);
        $inner->expects($this->once())->method('load')
            ->with(self::PARENT_ID, $request, $context, $criteria)
            ->willReturn($response);

        $config = $this->createStub(SystemConfigService::class);
        $config->method('getBool')->willReturn($hideCloseout);
        $closeout = $this->createStub(AbstractProductCloseoutFilterFactory::class);
        $closeout->method('create')->willReturn(new ProductCloseoutFilter());

        $route = new MainVariantProductDetailRoute($inner, $repository, $config, $closeout);

        $this->assertSame($response, $route->load(self::PARENT_ID, $request, $context, $criteria));

        return $this->searched;
    }

    private function assertMainVariant(?string $id, SalesChannelProductEntity $product): void
    {
        $extension = $product->getExtension('shopbiteMainVariant');

        $this->assertInstanceOf(MainVariantStruct::class, $extension);
        $this->assertSame($id, $extension->id);
        $this->assertSame('shopbite_main_variant', $extension->getApiAlias());
    }

    private function repositoryFinding(?string $id): SalesChannelRepository
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects($this->once())->method('searchIds')->willReturnCallback(
            function (Criteria $criteria) use ($id): IdSearchResult {
                $this->searched = $criteria;

                return IdSearchResult::fromIds($id === null ? [] : [$id], $criteria, Context::createDefaultContext());
            }
        );

        return $repository;
    }

    private function repositoryWithoutQuery(): SalesChannelRepository
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects($this->never())->method($this->anything());

        return $repository;
    }

    private function variant(string $id, ?string $mainVariantId): SalesChannelProductEntity
    {
        $product = $this->product($id);
        $product->setParentId(self::PARENT_ID);
        $product->setVariantListingConfig(new VariantListingConfig(true, $mainVariantId, null));

        return $product;
    }

    private function product(string $id): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId($id);

        return $product;
    }
}
