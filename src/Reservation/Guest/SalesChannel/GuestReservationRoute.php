<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest\SalesChannel;

use ShopBite\Reservation\Entry;
use ShopBite\Reservation\Guest\GuestDesk;
use ShopBite\Reservation\Guest\GuestKey;
use ShopBite\Reservation\Guest\GuestLimits;
use ShopBite\Reservation\Push\GuestDevices;
use ShopBite\Reservation\Push\PushDevice;
use ShopBite\Reservation\RequestFields;
use ShopBite\Reservation\ReservationSettings;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Store API for guests who ask for a table online, without a login. Who is logged in finds the request
 * in the account as well (CustomerReservationRoute). Contract: README, "Table requests by guests". All of it is POST: the code of a reservation is in the body, because an
 * address ends up in logs.
 *
 * @psalm-api Registered through routes.xml
 */
#[Route(
    path: '/store-api/shopbite/reservation',
    name: 'store-api.shopbite.reservation.',
    defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]],
    methods: ['POST'],
)]
final readonly class GuestReservationRoute
{
    /** Longer than any code. */
    private const int MAX_CODE = 100;

    public function __construct(private GuestDesk $desk, private GuestLimits $limits, private GuestDevices $devices)
    {
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/options', name: 'options')]
    public function options(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->limits->answer($request->getClientIp(), function () use ($request, $context): array {
            $fields = new RequestFields($request->request->all(), ['people', 'day', 'time']);

            return $this->desk->options(
                $context->getSalesChannelId(),
                $fields->int('people', 1, ReservationSettings::MAX_PEOPLE),
                $fields->day('day'),
                $fields->matching('time', '/^([01]\d|2[0-3]):[0-5]\d$/D', 'must be a time like 19:00.'),
                $context->getContext(),
            );
        });
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '', name: 'request')]
    public function request(Request $request, SalesChannelContext $context): JsonResponse
    {
        $isNew = false;
        $response = $this->limits->answer($request->getClientIp(), function () use ($request, $context, &$isNew): array {
            [$reservation, $isNew] = $this->desk->request($context->getSalesChannelId(), Entry::byGuest($request->request->all()), $request->getClientIp(), $context->getContext(), self::customerId($context));

            return $reservation;
        });

        return $isNew ? $response->setStatusCode(Response::HTTP_CREATED) : $response;
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/status', name: 'status')]
    public function status(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->limits->answer($request->getClientIp(), fn (): array => $this->desk->status($context->getSalesChannelId(), self::code($request)));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/cancel', name: 'cancel')]
    public function cancel(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->limits->answer($request->getClientIp(), fn (): array => $this->desk->cancel($context->getSalesChannelId(), self::code($request), $context->getContext()));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/push', name: 'push.status')]
    public function pushStatus(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->limits->answer($request->getClientIp(), function () use ($request, $context): array {
            $fields = new RequestFields($request->request->all(), ['code', 'endpoint']);

            return $this->devices->status($context->getSalesChannelId(), self::key($fields), PushDevice::endpoint($fields));
        });
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/push/subscribe', name: 'push.subscribe')]
    public function subscribe(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->limits->answer($request->getClientIp(), function () use ($request, $context): array {
            $fields = new RequestFields($request->request->all(), ['code', ...PushDevice::FIELDS]);

            return $this->devices->subscribe($context->getSalesChannelId(), self::key($fields), PushDevice::fromFields($fields), $request->getClientIp());
        });
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/push/unsubscribe', name: 'push.unsubscribe')]
    public function unsubscribe(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->limits->answer($request->getClientIp(), function () use ($request, $context): array {
            $fields = new RequestFields($request->request->all(), ['code', 'endpoint']);

            return $this->devices->unsubscribe($context->getSalesChannelId(), self::key($fields), PushDevice::endpoint($fields));
        });
    }

    private static function key(RequestFields $fields): GuestKey
    {
        return GuestKey::code($fields->text('code', self::MAX_CODE));
    }

    /**
     * Of the account that is logged in. A customer without an account (an order as a guest) has none.
     */
    private static function customerId(SalesChannelContext $context): ?string
    {
        $customer = $context->getCustomer();

        return $customer === null || $customer->getGuest() ? null : $customer->getId();
    }

    private static function code(Request $request): string
    {
        return new RequestFields($request->request->all(), ['code'])->text('code', self::MAX_CODE);
    }
}
