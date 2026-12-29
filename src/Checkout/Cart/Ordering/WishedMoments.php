<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Ordering;

use ShopBite\Time\IsoInstant;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Carries the wished moment of an order request to the order check and the checked result to the
 * order, only while that order is placed (PreorderSubscriber).
 *
 * Kept by the context object of the request and nowhere else: an extension on the cart would be
 * stored with it when the order is refused, and one on the context would show in answers. An entry
 * ends with the order attempt, at the latest with the context object, so a worker that serves many
 * requests never sees the moment of another one.
 */
final readonly class WishedMoments
{
    /** @var \WeakMap<SalesChannelContext, Wish> */
    private \WeakMap $wishes;

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct()
    {
        /** @var \WeakMap<SalesChannelContext, Wish> $wishes */
        $wishes = new \WeakMap();
        $this->wishes = $wishes;
    }

    /**
     * Whatever the request sent; null is the same as not sent. Replaces the wish of an earlier
     * order attempt in the same context.
     */
    public function remember(SalesChannelContext $context, mixed $sent): void
    {
        $this->forget($context);
        if ($sent !== null) {
            $this->wishes->offsetSet($context, new Wish(IsoInstant::parse($sent)));
        }
    }

    public function of(SalesChannelContext $context): ?Wish
    {
        return $this->wishes->offsetExists($context) ? $this->wishes->offsetGet($context) : null;
    }

    /**
     * The result of the latest check; a cart is checked several times while an order is placed.
     */
    public function decide(SalesChannelContext $context, Wish $wish, ?Preorder $preorder): void
    {
        $this->wishes->offsetSet($context, new Wish($wish->moment, $preorder));
    }

    public function forget(SalesChannelContext $context): void
    {
        $this->wishes->offsetUnset($context);
    }
}
