<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @psalm-api Registered through services.xml
 */
#[AsMessageHandler(handles: PushRoundsTask::class)]
final class PushRoundsHandler extends ScheduledTaskHandler
{
    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(EntityRepository $scheduledTaskRepository, LoggerInterface $logger, private readonly PushRounds $rounds)
    {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    #[\Override]
    public function __invoke(ScheduledTask $task): void
    {
        parent::__invoke($task);
        $this->rounds->rest();
    }

    #[\Override]
    public function run(): void
    {
        $this->rounds->run();
    }
}
