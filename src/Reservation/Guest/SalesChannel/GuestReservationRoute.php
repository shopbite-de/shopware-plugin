<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest\SalesChannel;

use ShopBite\Reservation\Entry;
use ShopBite\Reservation\Guest\GuestDesk;
use ShopBite\Reservation\Guest\GuestLimits;
use ShopBite\Reservation\RequestFields;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationSettings;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Store API for guests who ask for a table online, without a login. Contract: README, "Table
 * requests by guests". All of it is POST: the code of a reservation is in the body, because an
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

    public function __construct(private GuestDesk $desk, private GuestLimits $limits)
    {
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/options', name: 'options')]
    public function options(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->answer($request, function () use ($request, $context): array {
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
        $response = $this->answer($request, function () use ($request, $context, &$isNew): array {
            [$reservation, $isNew] = $this->desk->request($context->getSalesChannelId(), Entry::byGuest($request->request->all()), $request->getClientIp(), $context->getContext());

            return $reservation;
        });

        return $isNew ? $response->setStatusCode(Response::HTTP_CREATED) : $response;
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/status', name: 'status')]
    public function status(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->answer($request, fn (): array => $this->desk->status($context->getSalesChannelId(), self::code($request)));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/cancel', name: 'cancel')]
    public function cancel(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->answer($request, fn (): array => $this->desk->cancel($context->getSalesChannelId(), self::code($request), $context->getContext()));
    }

    private static function code(Request $request): string
    {
        return new RequestFields($request->request->all(), ['code'])->text('code', self::MAX_CODE);
    }

    /**
     * The limit of the client comes before anything is read.
     *
     * @param callable(): array<string, mixed> $work
     */
    private function answer(Request $request, callable $work): JsonResponse
    {
        try {
            $this->limits->ask($request->getClientIp());
            $response = new JsonResponse($work());
        } catch (ReservationRefused $refused) {
            $response = $refused->toResponse();
        }
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
