<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Expiry;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @psalm-api Registered through services.xml
 */
#[AsMessageHandler(handles: ExpireRequestsTask::class)]
final class ExpireRequestsHandler extends ScheduledTaskHandler
{
    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(EntityRepository $scheduledTaskRepository, LoggerInterface $logger, private readonly RequestExpiry $expiry)
    {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    #[\Override]
    public function run(): void
    {
        $this->expiry->run();
    }
}
