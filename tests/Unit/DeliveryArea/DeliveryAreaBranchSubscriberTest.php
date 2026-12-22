<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\DeliveryArea\DeliveryAreaBranchSubscriber;
use ShopBite\DeliveryArea\DeliveryAreaDefinition;
use ShopBite\Holiday\HolidayDefinition;
use ShopBite\Order\BranchAccessException;
use ShopBite\Staff\BranchBinding;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\ContextSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\BeforeEntityAggregationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntitySearchedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

#[CoversClass(DeliveryAreaBranchSubscriber::class)]
#[CoversClass(BranchAccessException::class)]
#[UsesClass(DeliveryAreaDefinition::class)]
#[UsesClass(BranchBinding::class)]
class DeliveryAreaBranchSubscriberTest extends TestCase
{
    private const string USER = '0190000000007000800000000000a001';
    private const string OWN = '0190000000007000800000000000b001';
    private const string OTHER = '0190000000007000800000000000b002';
    private const string OWN_AREA = '0190000000007000800000000000c001';
    private const string OTHER_AREA = '0190000000007000800000000000c002';

    public function testSubscribedEvents(): void
    {
        $this->assertSame(
            [EntitySearchedEvent::class, BeforeEntityAggregationEvent::class, EntityWriteEvent::class, KernelEvents::CONTROLLER],
            array_keys(DeliveryAreaBranchSubscriber::getSubscribedEvents()),
        );
    }

    public function testBoundUserFindsOnlyAreasOfTheirBranches(): void
    {
        $this->assertEquals([new EqualsAnyFilter('salesChannelId', [self::OWN])], $this->filters([self::OWN]));
        $this->assertEquals([new EqualsAnyFilter('salesChannelId', ['00000000000000000000000000000000'])], $this->filters(['unreadable']));

        $criteria = new Criteria();
        $this->subscriber([self::OWN])->onSearch(new BeforeEntityAggregationEvent($criteria, new DeliveryAreaDefinition(), $this->context()));
        $this->assertCount(1, $criteria->getFilters());
    }

    public function testNoFilterForOthersAndOtherEntities(): void
    {
        $this->assertSame([], $this->filters(null));
        $this->assertSame([], $this->filters([self::OWN], new SalesChannelApiSource(self::OWN)));

        $criteria = new Criteria();
        $this->subscriber([self::OWN])->onSearch(new EntitySearchedEvent($criteria, new HolidayDefinition(), $this->context()));
        $this->assertSame([], $criteria->getFilters());
    }

    public function testBoundUserWritesAreasOfTheirBranches(): void
    {
        $this->write([
            $this->command(InsertCommand::class, 'new', self::OWN),
            $this->command(UpdateCommand::class, self::OWN_AREA),
            $this->command(DeleteCommand::class, self::OWN_AREA),
        ]);
        $this->addToAssertionCount(1);
    }

    public function testCreatingAnAreaForAnotherBranchIsRefused(): void
    {
        $this->expectException(BranchAccessException::class);
        $this->expectExceptionMessage('another branch');

        $this->write([$this->command(InsertCommand::class, 'new', self::OTHER)]);
    }

    public function testUpdatingAnAreaOfAnotherBranchIsRefused(): void
    {
        $this->expectException(BranchAccessException::class);

        $this->write([$this->command(UpdateCommand::class, self::OTHER_AREA)]);
    }

    public function testDeletingAnAreaOfAnotherBranchIsRefused(): void
    {
        $this->expectException(BranchAccessException::class);

        $this->write([$this->command(DeleteCommand::class, self::OTHER_AREA)]);
    }

    public function testMovingAnAreaToAnotherBranchIsRefused(): void
    {
        $this->expectException(BranchAccessException::class);

        $this->write([$this->command(UpdateCommand::class, self::OWN_AREA, self::OTHER)]);
    }

    public function testTakingAnAreaFromAnotherBranchIsRefused(): void
    {
        $this->expectException(BranchAccessException::class);

        $this->write([$this->command(UpdateCommand::class, self::OTHER_AREA, self::OWN)]);
    }

    public function testBoundUsersCannotCloneAreas(): void
    {
        $this->expectException(BranchAccessException::class);
        $this->expectExceptionMessage('cannot clone');

        $this->request([self::OWN], 'api.clone');
    }

    public function testOtherUsersEntitiesAndRoutesAreNotStopped(): void
    {
        $this->request(null, 'api.clone');
        $this->request([self::OWN], 'api.clone', 'product');
        $this->request([self::OWN], 'api.shopbite_delivery_area.detail');
        $this->addToAssertionCount(1);
    }

    public function testUnboundUsersSystemScopeAndOtherEntitiesAreNotChecked(): void
    {
        $this->write([$this->command(DeleteCommand::class, self::OTHER_AREA)], null);
        $this->write([$this->command(DeleteCommand::class, self::OTHER_AREA, entity: 'shopbite_holiday')]);
        $this->context()->scope(Context::SYSTEM_SCOPE, function (Context $context): void {
            $this->write([$this->command(DeleteCommand::class, self::OTHER_AREA)], context: $context);
        });
        $this->addToAssertionCount(1);
    }

    /**
     * @param list<string>|null $binding
     */
    private function request(?array $binding, string $route, string $entity = 'shopbite-delivery-area'): void
    {
        $request = new Request(attributes: [
            '_route' => $route,
            'entity' => $entity,
            PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT => $this->context(),
        ]);
        $this->subscriber($binding)->onController(new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            static fn (): null => null,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        ));
    }

    /**
     * @param list<string>|null $binding
     *
     * @return list<\Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter>
     */
    private function filters(?array $binding, ContextSource $source = new AdminApiSource(self::USER)): array
    {
        $criteria = new Criteria();
        $this->subscriber($binding)->onSearch(new EntitySearchedEvent($criteria, new DeliveryAreaDefinition(), new Context($source)));

        return $criteria->getFilters();
    }

    /**
     * @param list<WriteCommand> $commands
     * @param list<string>|null  $binding
     */
    private function write(array $commands, ?array $binding = [self::OWN], ?Context $context = null): void
    {
        $this->subscriber($binding)->onWrite(EntityWriteEvent::create(WriteContext::createFromContext($context ?? $this->context()), $commands));
    }

    /**
     * @param list<string>|null $binding
     */
    private function subscriber(?array $binding): DeliveryAreaBranchSubscriber
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(static fn (string $sql, array $params): mixed => str_contains($sql, 'FROM `user`')
            ? ($binding === null ? null : json_encode(['shopbite_sales_channel_ids' => $binding]))
            : match ($params['id']) {
                Uuid::fromHexToBytes(self::OWN_AREA) => self::OWN,
                Uuid::fromHexToBytes(self::OTHER_AREA) => self::OTHER,
                default => false,
            });

        return new DeliveryAreaBranchSubscriber(new BranchBinding($connection), $connection);
    }

    private function context(): Context
    {
        return new Context(new AdminApiSource(self::USER));
    }

    /**
     * @param class-string<WriteCommand> $class
     */
    private function command(string $class, string $id, ?string $salesChannelId = null, string $entity = DeliveryAreaDefinition::ENTITY_NAME): WriteCommand
    {
        $command = $this->createStub($class);
        $command->method('getEntityName')->willReturn($entity);
        $command->method('getPrimaryKey')->willReturn(['id' => Uuid::isValid($id) ? Uuid::fromHexToBytes($id) : $id]);
        $command->method('getPayload')->willReturn($salesChannelId === null ? [] : ['sales_channel_id' => Uuid::fromHexToBytes($salesChannelId)]);

        return $command;
    }
}
