<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

use Doctrine\DBAL\Connection;
use ShopBite\Order\BranchAccessException;
use ShopBite\Order\OrderBranchFilterSubscriber;
use ShopBite\Staff\BranchBinding;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\BeforeEntityAggregationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntitySearchedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\Routing\KernelListenerPriorities;
use Shopware\Core\PlatformRequest;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Admin API users bound to branches (BranchBinding) read and write only the delivery areas of
 * these sales channels, as with the restaurant settings. No other entity has an association to
 * the areas, so no association reaches them past the search events. Cloning does (it reads
 * without events and writes in system scope), so bound users cannot clone areas at all.
 * Admins, integrations, unbound users and the system scope are unchanged.
 *
 * @psalm-api
 */
final readonly class DeliveryAreaBranchSubscriber implements EventSubscriberInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(
        private BranchBinding $branchBinding,
        private Connection $connection,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            EntitySearchedEvent::class => 'onSearch',
            BeforeEntityAggregationEvent::class => 'onSearch',
            EntityWriteEvent::class => 'onWrite',
            // when the context is resolved, as in OrderBranchRouteSubscriber
            KernelEvents::CONTROLLER => ['onController', KernelListenerPriorities::KERNEL_CONTROLLER_EVENT_SCOPE_VALIDATE_POST],
        ];
    }

    public function onSearch(EntitySearchedEvent|BeforeEntityAggregationEvent $event): void
    {
        if ($event->getDefinition()->getEntityName() !== DeliveryAreaDefinition::ENTITY_NAME) {
            return;
        }
        $salesChannelIds = $this->branches($event->getContext());
        if ($salesChannelIds !== null) {
            $event->getCriteria()->addFilter(new EqualsAnyFilter('salesChannelId', $salesChannelIds ?: [OrderBranchFilterSubscriber::NO_SALES_CHANNEL]));
        }
    }

    public function onWrite(EntityWriteEvent $event): void
    {
        $commands = array_filter(
            $event->getCommands(),
            /** @psalm-suppress InternalMethod write commands are internal, the event hands out nothing else */
            static fn (WriteCommand $command): bool => $command->getEntityName() === DeliveryAreaDefinition::ENTITY_NAME,
        );
        if ($commands === []) {
            return;
        }
        $allowed = $this->branches($event->getContext());
        if ($allowed === null) {
            return;
        }
        foreach ($commands as $command) {
            foreach ($this->salesChannelsOf($command) as $salesChannelId) {
                if ($salesChannelId === null || !BranchBinding::permits($allowed, $salesChannelId)) {
                    throw BranchAccessException::deliveryArea();
                }
            }
        }
    }

    public function onController(ControllerEvent $event): void
    {
        $attributes = $event->getRequest()->attributes;
        if ($attributes->get('_route') !== 'api.clone'
            || str_replace('-', '_', (string) $attributes->get('entity')) !== DeliveryAreaDefinition::ENTITY_NAME
        ) {
            return;
        }
        $context = $attributes->get(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT);
        if ($context instanceof Context && $this->branches($context) !== null) {
            throw BranchAccessException::deliveryAreaClone();
        }
    }

    /**
     * The sales channel the area belongs to and the one the command would give it; null where it
     * cannot be resolved (refused).
     *
     * @psalm-suppress InternalMethod
     *
     * @return list<string|null>
     */
    private function salesChannelsOf(WriteCommand $command): array
    {
        $salesChannelIds = [];
        if (!$command instanceof InsertCommand) {
            $stored = $this->connection->fetchOne(
                'SELECT LOWER(HEX(sales_channel_id)) FROM shopbite_delivery_area WHERE id = :id',
                ['id' => $command->getPrimaryKey()['id'] ?? ''],
            );
            $salesChannelIds[] = \is_string($stored) ? $stored : null;
        }
        $payload = $command->getPayload();
        if ($command instanceof InsertCommand || \array_key_exists('sales_channel_id', $payload)) {
            $written = $payload['sales_channel_id'] ?? null;
            $salesChannelIds[] = \is_string($written) ? bin2hex($written) : null;
        }

        return $salesChannelIds;
    }

    /**
     * @return list<string>|null null = not restricted
     */
    private function branches(Context $context): ?array
    {
        if ($context->getScope() === Context::SYSTEM_SCOPE || !$context->getSource() instanceof AdminApiSource) {
            return null;
        }

        return $this->branchBinding->salesChannelIds($context);
    }
}
