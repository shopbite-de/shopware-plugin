<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest;

use ShopBite\Reservation\ReservationRefused;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;

/**
 * What one client can cause, with Shopware's rate limiter. The limits are in
 * Resources/config/packages/shopware.yaml, where a shop can change them under the same names.
 *
 * The address is that of the guest only when Shopware trusts the storefront's X-Forwarded-For
 * (TRUSTED_PROXIES). Otherwise all guests are one client.
 */
final readonly class GuestLimits
{
    private const string ASK = 'shopbite_reservation_ask';
    private const string SEND = 'shopbite_reservation_send';
    private const string SEND_DAILY = 'shopbite_reservation_send_daily';

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private RateLimiter $limiter)
    {
    }

    /**
     * Every call of a guest route, before anything is read.
     */
    public function ask(?string $address): void
    {
        $this->accept(self::ASK, $address);
    }

    /**
     * A new request that could get a table.
     */
    public function send(?string $address): void
    {
        $this->accept(self::SEND, $address);
        $this->accept(self::SEND_DAILY, $address);
    }

    private function accept(string $limit, ?string $address): void
    {
        try {
            $this->limiter->ensureAccepted($limit, self::client($address));
        } catch (RateLimitExceededException $exception) {
            throw ReservationRefused::tooMany(max(1, $exception->getWaitTime()));
        }
    }

    /**
     * One client has a whole /64 of IPv6 addresses to choose from, so that is what counts.
     */
    private static function client(?string $address): string
    {
        $bytes = $address === null ? false : @inet_pton($address);
        if ($bytes === false) {
            return 'unknown';
        }
        if (str_starts_with($bytes, str_repeat("\0", 10) . "\xff\xff")) {
            // An IPv4 address written as IPv6.
            $bytes = substr($bytes, 12);
        }

        return bin2hex(substr($bytes, 0, 8));
    }
}
