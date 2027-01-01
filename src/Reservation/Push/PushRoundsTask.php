<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * See PushRounds. A reminder is at most this much later than its moment, plus the queue.
 *
 * @psalm-api Registered through services.xml
 */
final class PushRoundsTask extends ScheduledTask
{
    private const int FIVE_MINUTES = 300;

    #[\Override]
    public static function getTaskName(): string
    {
        return 'shopbite.reservation.push_messages';
    }

    #[\Override]
    public static function getDefaultInterval(): int
    {
        return self::FIVE_MINUTES;
    }

    #[\Override]
    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
