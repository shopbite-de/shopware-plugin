<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Product\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\Product\SalesChannel\MainVariantProductDetailRoute;
use ShopBite\Product\SalesChannel\MainVariantStruct;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\DataAbstractionLayer\VariantListingConfig;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SalesChannel\Detail\AbstractProductDetailRoute;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductDetailRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilter;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VariantListingConfigField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\VariantListingConfigFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validation;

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

    public function testNoConfigurationIsNullWithoutAQuery(): void
    {
        $product = $this->variant(self::VARIANT_ID, null);
        $product->setVariantListingConfig(null);

        $this->load($product, $this->repositoryWithoutQuery());

        $this->assertMainVariant(null, $product);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function ownConfigurationsWithoutAMainVariant(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [[]];
        yield 'displayParent only' => [['displayParent' => true]];
    }

    /**
     * @param array<string, mixed>|null $written
     */
    #[DataProvider('ownConfigurationsWithoutAMainVariant')]
    public function testMainVariantOfTheParentIsNamedForAnotherVariantWithItsOwnConfiguration(?array $written): void
    {
        $product = $this->variant(self::VARIANT_ID, null);
        $product->setVariantListingConfig($this->storedByShopware($written));

        $criteria = $this->load($product, $this->repositoryFinding(self::MAIN_ID), parents: $this->parentNaming(self::MAIN_ID));

        $this->assertMainVariant(self::MAIN_ID, $product);
        $this->assertEquals([
            new EqualsFilter('product.parentId', self::PARENT_ID),
            new ProductAvailableFilter(self::SALES_CHANNEL_ID, ProductVisibilityDefinition::VISIBILITY_LINK),
        ], $criteria?->getFilters());
    }

    /**
     * @param array<string, mixed>|null $written
     */
    #[DataProvider('ownConfigurationsWithoutAMainVariant')]
    public function testMainVariantInTheAnswerIsNamedDespiteItsOwnConfiguration(?array $written): void
    {
        $product = $this->variant(self::MAIN_ID, null);
        $product->setVariantListingConfig($this->storedByShopware($written));

        $this->load($product, $this->repositoryWithoutQuery(), parents: $this->parentNaming(self::MAIN_ID));

        $this->assertMainVariant(self::MAIN_ID, $product);
    }

    public function testUnavailableMainVariantOfTheParentIsNotNamedForAVariantWithItsOwnConfiguration(): void
    {
        $product = $this->variant(self::VARIANT_ID, null);

        $criteria = $this->load($product, $this->repositoryFinding(null), hideCloseout: true, parents: $this->parentNaming(self::MAIN_ID));

        $this->assertMainVariant(null, $product);
        $this->assertContainsEquals(new ProductCloseoutFilter(), $criteria?->getFilters() ?? []);
    }

    public function testNoMainVariantOnTheParentIsNull(): void
    {
        $product = $this->variant(self::VARIANT_ID, null);

        $this->load($product, $this->repositoryWithoutQuery(), parents: $this->parentNaming(null));

        $this->assertMainVariant(null, $product);
    }

    public function testParentWithoutAMainVariantIsNotLoadedAgain(): void
    {
        $product = $this->product(self::PARENT_ID);
        $product->setChildCount(2);
        $product->setVariantListingConfig(new VariantListingConfig(true, null, null));

        $this->load($product, $this->repositoryWithoutQuery());

        $this->assertMainVariant(null, $product);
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
    private function load(
        SalesChannelProductEntity $product,
        SalesChannelRepository $repository,
        bool $hideCloseout = false,
        ?EntityRepository $parents = null,
    ): ?Criteria {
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

        $route = new MainVariantProductDetailRoute($inner, $repository, $config, $closeout, $parents ?? $this->parentsWithoutQuery());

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

    /**
     * The parent is read once, with nothing but its listing configuration.
     */
    private function parentNaming(?string $mainVariantId): EntityRepository
    {
        $parent = new PartialEntity();
        $parent->setUniqueIdentifier(self::PARENT_ID);
        $parent->internalSetEntityData(ProductDefinition::ENTITY_NAME, new FieldVisibility([]));
        $parent->set('variantListingConfig', new VariantListingConfig(null, $mainVariantId, null));

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('search')->willReturnCallback(
            function (Criteria $criteria, Context $context) use ($parent): EntitySearchResult {
                $this->assertSame([self::PARENT_ID], $criteria->getIds());
                $this->assertSame(['variantListingConfig'], $criteria->getFields());

                return new EntitySearchResult(ProductDefinition::ENTITY_NAME, 1, new EntityCollection([$parent]), null, $criteria, $context);
            }
        );

        return $repository;
    }

    private function parentsWithoutQuery(): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method($this->anything());

        return $repository;
    }

    /**
     * What Shopware stores and reads back when a client writes this configuration on a variant.
     *
     * @param array<string, mixed>|null $written
     */
    private function storedByShopware(?array $written): VariantListingConfig
    {
        $definition = new ProductDefinition();
        $field = new VariantListingConfigField('variant_listing_config', 'variantListingConfig');
        $serializer = new VariantListingConfigFieldSerializer(
            $this->createStub(DefinitionInstanceRegistry::class),
            Validation::createValidator(),
        );
        $stored = iterator_to_array($serializer->encode(
            $field,
            new EntityExistence(ProductDefinition::ENTITY_NAME, [], true, false, false, []),
            new KeyValuePair('variantListingConfig', $written, true),
            new WriteParameterBag($definition, WriteContext::createFromContext(Context::createDefaultContext()), '', new WriteCommandQueue()),
        ));

        $config = $serializer->decode($field, $stored['variant_listing_config']);

        // Not null: Shopware does not let the variant inherit the configuration of the parent
        $this->assertInstanceOf(VariantListingConfig::class, $config);

        return $config;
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
