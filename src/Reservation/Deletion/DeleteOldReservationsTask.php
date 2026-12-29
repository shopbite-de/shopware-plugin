<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Deletion;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * Once a day: deletes reservations past their deletion period.
 *
 * @psalm-api Registered through services.xml
 */
final class DeleteOldReservationsTask extends ScheduledTask
{
    #[\Override]
    public static function getTaskName(): string
    {
        return 'shopbite.reservation.delete_old';
    }

    #[\Override]
    public static function getDefaultInterval(): int
    {
        return self::DAILY;
    }

    #[\Override]
    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
