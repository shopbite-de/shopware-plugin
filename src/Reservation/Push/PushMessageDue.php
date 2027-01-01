<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/**
 * Wakes a worker for one planned message. It says nothing but the id: what is sent, and whether, is
 * in the database at that moment (PushSender). One too many does nothing, and for a lost one the
 * scheduled task makes another.
 */
final readonly class PushMessageDue implements AsyncMessageInterface
{
    public function __construct(public string $id)
    {
    }
}
