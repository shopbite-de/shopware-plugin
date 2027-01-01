<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @psalm-api Registered through services.xml
 */
#[AsMessageHandler]
final readonly class PushMessageHandler
{
    public function __construct(private PushSender $sender)
    {
    }

    public function __invoke(PushMessageDue $message): void
    {
        $this->sender->send($message->id);
    }
}
