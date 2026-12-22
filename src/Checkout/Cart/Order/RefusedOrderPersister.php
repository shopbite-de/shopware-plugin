<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Order;

use ShopBite\Checkout\Cart\DeliveryArea\DeliveryAreaError;
use ShopBite\Checkout\Cart\Ordering\OrderingClosedError;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\Exception\InvalidCartException;
use Shopware\Core\Checkout\Cart\Order\OrderPersisterInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * An order that only the plugin's own rules refuse is an expected answer, not a server fault
 * (OrderRefusedException). As soon as another cart error blocks the order, Shopware's
 * exception stays as it is.
 *
 * @psalm-api
 */
final readonly class RefusedOrderPersister implements OrderPersisterInterface
{
    public function __construct(private OrderPersisterInterface $decorated)
    {
    }

    #[\Override]
    public function persist(Cart $cart, SalesChannelContext $context): string
    {
        try {
            return $this->decorated->persist($cart, $context);
        } catch (InvalidCartException $exception) {
            throw self::isOwnRefusal($cart->getErrors()) ? new OrderRefusedException($exception) : $exception;
        }
    }

    private static function isOwnRefusal(ErrorCollection $errors): bool
    {
        $blocking = $errors->filter(static fn (Error $error): bool => $error->blockOrder());

        return $blocking->count() > 0
            && $blocking->filter(static fn (Error $error): bool => !$error instanceof OrderingClosedError && !$error instanceof DeliveryAreaError)->count() === 0;
    }
}
