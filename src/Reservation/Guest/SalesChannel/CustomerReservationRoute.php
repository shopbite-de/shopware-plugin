<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest\SalesChannel;

use ShopBite\Reservation\Guest\GuestDesk;
use ShopBite\Reservation\Guest\GuestLimits;
use ShopBite\Reservation\RequestFields;
use ShopBite\Reservation\ReservationRefused;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Store API for the tables in the account of a customer. Contract: README, "In the account of a
 * customer". Whose they are says only the login: Shopware refuses everybody without an account
 * before it gets here.
 *
 * @psalm-api Registered through routes.xml
 */
#[Route(
    path: '/store-api/shopbite/account/reservations',
    name: 'store-api.shopbite.account.reservations.',
    defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID], PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED => true],
    methods: ['POST'],
)]
final readonly class CustomerReservationRoute
{
    private const int DEFAULT_LIMIT = 20;
    private const int MAX_LIMIT = 50;
    private const int MAX_PAGE = 1000;

    public function __construct(private GuestDesk $desk, private GuestLimits $limits)
    {
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '', name: 'list')]
    public function list(Request $request, SalesChannelContext $context, CustomerEntity $customer): JsonResponse
    {
        return $this->limits->answer($request->getClientIp(), function () use ($request, $context, $customer): array {
            $fields = new RequestFields($request->request->all(), ['page', 'limit']);

            return $this->desk->listOfCustomer(
                $context->getSalesChannelId(),
                $customer->getId(),
                $fields->has('page') ? $fields->int('page', 1, self::MAX_PAGE) : 1,
                $fields->has('limit') ? $fields->int('limit', 1, self::MAX_LIMIT) : self::DEFAULT_LIMIT,
            );
        });
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/{id}', name: 'status')]
    public function status(string $id, Request $request, SalesChannelContext $context, CustomerEntity $customer): JsonResponse
    {
        return $this->limits->answer($request->getClientIp(), fn (): array => $this->desk->statusOfCustomer($context->getSalesChannelId(), $customer->getId(), self::known($id)));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/{id}/cancel', name: 'cancel')]
    public function cancel(string $id, Request $request, SalesChannelContext $context, CustomerEntity $customer): JsonResponse
    {
        return $this->limits->answer($request->getClientIp(), fn (): array => $this->desk->cancelOfCustomer($context->getSalesChannelId(), $customer->getId(), self::known($id), $context->getContext()));
    }

    /**
     * What is no id gets the answer of one that nothing has.
     */
    private static function known(string $id): string
    {
        return preg_match('/^[0-9a-f]{32}$/D', $id) === 1 ? $id : throw new ReservationRefused(ReservationRefused::NOT_FOUND);
    }
}
