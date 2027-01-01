<?php

declare(strict_types=1);

namespace ShopBite\Config\SalesChannel;

use function Psl\Type\string;

use ShopBite\Fulfillment\ShippingMethodLeadTimes;
use ShopBite\Reservation\Guest\GuestDesk;
use ShopBite\Reservation\Push\GuestDevices;
use ShopBite\Settings\RestaurantSettings;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @psalm-api
 */
#[Route(defaults: ['_routeScope' => ['store-api']])]
final readonly class ShopBiteConfigRoute
{
    public function __construct(
        private SystemConfigService $systemConfigService,
        private ShippingMethodLeadTimes $leadTimes,
        private RestaurantSettings $settings,
        private GuestDesk $guests,
        private GuestDevices $devices,
    ) {
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function getDecorated(): AbstractShopBiteConfigRoute
    {
        throw new DecorationPatternException(self::class);
    }

    #[Route(
        path: '/store-api/shopbite/config',
        name: 'store-api.shopbite.config.get',
        defaults: ['_httpCache' => false],
        methods: ['GET']
    )]
    public function load(SalesChannelContext $context): ShopBiteConfigRouteResponse
    {
        $salesChannelId = $context->getSalesChannelId();

        $settings = $this->settings->read($salesChannelId, $context->getSalesChannel()->getNavigationCategoryId());

        return new ShopBiteConfigRouteResponse(new ShopBiteConfigStruct(
            $settings['orderingOpen'],
            $this->getOptionalString('addressStreet', $salesChannelId),
            $this->getOptionalString('addressPostalCode', $salesChannelId),
            $this->getOptionalString('addressCity', $salesChannelId),
            $this->getOptionalString('telephone', $salesChannelId),
            $this->getOptionalString('googleBusinessProfileUrl', $salesChannelId),
            $settings['menuCategoryId'],
            $this->leadTimes->storefront($salesChannelId, $context->getContext()),
            $settings['preorderDays'],
            $this->guests->form($salesChannelId),
            $this->devices->form($salesChannelId),
        ));
    }

    /**
     * Unset, non-string and blank values are returned as null.
     */
    private function getOptionalString(string $name, string $salesChannelId): ?string
    {
        $value = $this->systemConfigService->get('ShopBitePlugin.config.' . $name, $salesChannelId);

        if (!string()->matches($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
