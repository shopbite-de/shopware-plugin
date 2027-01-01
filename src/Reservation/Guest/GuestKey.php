<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest;

/**
 * What opens a reservation to its guest: its code, or the login of the customer and its id. Whether it
 * does, decides GuestDesk::theirs().
 */
final readonly class GuestKey
{
    private function __construct(
        #[\SensitiveParameter]
        public string $code,
        public ?string $customerId,
        public ?string $id,
    ) {
    }

    public static function code(#[\SensitiveParameter] string $code): self
    {
        return new self($code, null, null);
    }

    /**
     * @param string $customerId of the login, never from the body
     */
    public static function customer(string $customerId, string $id): self
    {
        return new self('', $customerId, $id);
    }
}
