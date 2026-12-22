<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea\SalesChannel;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * @psalm-api
 */
abstract readonly class AbstractDeliveryAreaRoute
{
    abstract public function getDecorated(): AbstractDeliveryAreaRoute;

    abstract public function load(Request $request, SalesChannelContext $context): DeliveryAreaRouteResponse;
}
