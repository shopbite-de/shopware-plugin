<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea\SalesChannel;

use ShopBite\DeliveryArea\DeliveryAreaMatcher;
use ShopBite\DeliveryArea\DeliveryAreas;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Whether the sales channel delivers to a postal code and locality, with the same matching as
 * the cart. Not cached, like the config route: the answer names prices.
 *
 * @psalm-api
 */
#[Route(defaults: ['_routeScope' => ['store-api']])]
final readonly class DeliveryAreaRoute extends AbstractDeliveryAreaRoute
{
    public function __construct(
        private DeliveryAreas $deliveryAreas,
    ) {
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod
     */
    #[\Override]
    public function getDecorated(): AbstractDeliveryAreaRoute
    {
        throw new DecorationPatternException(self::class);
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod
     */
    #[Route(
        path: '/store-api/shopbite/delivery-area',
        name: 'store-api.shopbite.delivery-area.get',
        defaults: ['_httpCache' => false],
        methods: ['GET', 'POST']
    )]
    #[\Override]
    public function load(Request $request, SalesChannelContext $context): DeliveryAreaRouteResponse
    {
        $parameters = ($request->isMethod(Request::METHOD_POST) ? $request->request : $request->query)->all();
        $postalCode = self::text($parameters, 'postalCode');
        if ($postalCode === '') {
            throw RoutingException::missingRequestParameter('postalCode');
        }
        $locality = self::text($parameters, 'locality');
        $countryId = self::text($parameters, 'countryId') ?: $context->getSalesChannel()->getCountryId();

        $areas = $this->deliveryAreas->active($context);
        if ($areas->count() === 0) {
            return new DeliveryAreaRouteResponse(new DeliveryAreaStruct(false, true, false, null));
        }
        $area = DeliveryAreas::find($areas, $postalCode, $locality, $countryId, $context);

        return new DeliveryAreaRouteResponse(new DeliveryAreaStruct(
            true,
            $area !== null,
            $locality === '' && $countryId === $context->getSalesChannel()->getCountryId() && DeliveryAreaMatcher::dependsOnLocality($areas, $postalCode),
            $area === null ? null : DeliveryAreas::present($area, $context),
        ));
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    private static function text(array $parameters, string $name): string
    {
        $value = $parameters[$name] ?? null;

        return \is_string($value) || \is_int($value) ? trim((string) $value) : '';
    }
}
