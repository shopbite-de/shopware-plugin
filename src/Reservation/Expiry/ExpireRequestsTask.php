<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Expiry;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * Writes down which requests have expired. Nothing waits for it, see RequestExpiry.
 *
 * @psalm-api Registered through services.xml
 */
final class ExpireRequestsTask extends ScheduledTask
{
    #[\Override]
    public static function getTaskName(): string
    {
        return 'shopbite.reservation.expire_requests';
    }

    #[\Override]
    public static function getDefaultInterval(): int
    {
        return self::HOURLY;
    }

    #[\Override]
    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
