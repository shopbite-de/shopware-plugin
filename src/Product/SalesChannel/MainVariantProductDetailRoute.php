<?php

declare(strict_types=1);

namespace ShopBite\Product\SalesChannel;

use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\DataAbstractionLayer\VariantListingConfig;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SalesChannel\Detail\AbstractProductDetailRoute;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductDetailRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;

/**
 * Names the configured main variant in the answer of the product route.
 *
 * Shopware answers a parent with its main variant or, without one, with any of the cheapest
 * variants, and does not say which case it was. The answer already carries the cache tag of the
 * parent, which Shopware invalidates when the parent or one of its variants is written.
 *
 * @psalm-api
 */
final class MainVariantProductDetailRoute extends AbstractProductDetailRoute
{
    public const string EXTENSION = 'shopbiteMainVariant';

    /**
     * @param SalesChannelRepository<SalesChannelProductCollection> $productRepository
     * @param EntityRepository<ProductCollection> $parentRepository
     */
    public function __construct(
        private readonly AbstractProductDetailRoute $inner,
        private readonly SalesChannelRepository $productRepository,
        private readonly SystemConfigService $config,
        private readonly AbstractProductCloseoutFilterFactory $closeoutFilterFactory,
        private readonly EntityRepository $parentRepository,
    ) {
    }

    #[\Override]
    public function getDecorated(): AbstractProductDetailRoute
    {
        return $this->inner;
    }

    #[\Override]
    public function load(string $productId, Request $request, SalesChannelContext $context, Criteria $criteria): ProductDetailRouteResponse
    {
        $response = $this->inner->load($productId, $request, $context, $criteria);
        $product = $response->getProduct();

        if ($product->getParentId() !== null || ($product->getChildCount() ?? 0) > 0) {
            $product->addExtension(self::EXTENSION, new MainVariantStruct($this->mainVariantId($product, $context)));
        }

        return $response;
    }

    private function mainVariantId(SalesChannelProductEntity $product, SalesChannelContext $context): ?string
    {
        // Variants inherit the configuration of their parent, unless one was written on the variant
        // itself (even as null, which Shopware stores as {"displayParent":null}). Without any
        // configuration, neither the variant nor the parent has one
        $config = $product->getVariantListingConfig();
        $mainVariantId = $config?->getMainVariantId();
        $parentId = $product->getParentId();

        if ($config !== null && $mainVariantId === null && $parentId !== null) {
            $mainVariantId = $this->mainVariantIdOfParent($parentId, $context);
        }

        // The product of the answer has passed the checks below in the core route (except in
        // Shopware 6.7.5.1, which does not hide a sold-out main variant when the parent is asked)
        if ($mainVariantId === null || $mainVariantId === $product->getId()) {
            return $mainVariantId;
        }

        $criteria = new Criteria([$mainVariantId])
            ->addFilter(new EqualsFilter('product.parentId', $parentId ?? $product->getId()))
            ->addFilter(new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_LINK))
            ->setTitle('shopbite::main-variant');

        if ($this->config->getBool('core.listing.hideCloseoutProductsWhenOutOfStock', $context->getSalesChannelId())) {
            $criteria->addFilter($this->closeoutFilterFactory->create($context));
        }

        return $this->productRepository->searchIds($criteria, $context)->firstId();
    }

    private function mainVariantIdOfParent(string $parentId, SalesChannelContext $context): ?string
    {
        // Not the sales channel repository: like the core route, read the parent whether or not it is available
        $criteria = new Criteria([$parentId])
            ->addFields(['variantListingConfig'])
            ->setTitle('shopbite::main-variant-of-parent');

        $config = $this->parentRepository->search($criteria, $context->getContext())->getEntities()->first()?->get('variantListingConfig');

        return $config instanceof VariantListingConfig ? $config->getMainVariantId() : null;
    }
}
