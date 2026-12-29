<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Ordering;

/**
 * The wished moment of one order request, see WishedMoments.
 */
final readonly class Wish
{
    public function __construct(
        /** Null when the request sent something that is no moment. */
        public ?\DateTimeImmutable $moment,
        /** Set once the order check accepted the moment for a later day. */
        public ?Preorder $preorder = null,
    ) {
    }
}
