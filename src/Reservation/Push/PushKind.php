<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

/**
 * What a message to the device of a guest says. When each one is planned and sent: PushPlan.
 */
enum PushKind: string
{
    case Confirmed = 'confirmed';
    case Declined = 'declined';
    /** Another day or time, by the staff. */
    case Moved = 'moved';
    /** By the staff. */
    case Cancelled = 'cancelled';
    /** The day before, at the time of the visit. */
    case ReminderDay = 'reminder24';
    /** Two hours before. */
    case ReminderHours = 'reminder2';

    /** @var list<self> */
    public const array REMINDERS = [self::ReminderDay, self::ReminderHours];
}
