<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Ordering;

/**
 * What OrderingWindow says to a wished moment: refused with a reason, accepted as an order of
 * today (nothing is written to it), or accepted for a later day.
 */
final readonly class WishDecision
{
    private function __construct(
        /** One of the WISH_* keys of OrderingWindow, null when accepted. */
        public ?string $refusal,
        /** Only for a later day. */
        public ?Preorder $preorder,
    ) {
    }

    public static function refused(string $reason): self
    {
        return new self($reason, null);
    }

    public static function today(): self
    {
        return new self(null, null);
    }

    public static function later(Preorder $preorder): self
    {
        return new self(null, $preorder);
    }
}
