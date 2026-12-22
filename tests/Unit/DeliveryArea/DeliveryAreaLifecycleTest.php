<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Fulfillment\MinuteDeliveryTimes;
use ShopBite\Migration\Migration1797897600CreateDeliveryAreaTable;
use ShopBite\Service\CustomFieldsInstaller;
use ShopBite\Service\OrderPrinterRoleInstaller;
use ShopBite\Service\StaffRoleInstaller;
use ShopBite\ShopBitePlugin;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Migration\MigrationCollection;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Symfony\Component\DependencyInjection\Container;

#[CoversClass(Migration1797897600CreateDeliveryAreaTable::class)]
#[CoversClass(ShopBitePlugin::class)]
#[UsesClass(MinuteDeliveryTimes::class)]
#[UsesClass(CustomFieldsInstaller::class)]
#[UsesClass(OrderPrinterRoleInstaller::class)]
#[UsesClass(StaffRoleInstaller::class)]
class DeliveryAreaLifecycleTest extends TestCase
{
    public function testMigrationOnlyCreatesTheTableAndMayRunAgain(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('executeStatement')
            ->with($this->stringContains('CREATE TABLE IF NOT EXISTS `shopbite_delivery_area`'));

        $migration = new Migration1797897600CreateDeliveryAreaTable();
        $migration->update($connection);
        $migration->updateDestructive($connection);

        $this->assertStringContainsString((string) $migration->getCreationTimestamp(), Migration1797897600CreateDeliveryAreaTable::class);
    }

    #[TestWith([false, true, 1])]
    #[TestWith([false, false, 0])]
    #[TestWith([true, true, 0])]
    public function testUninstallDropsTheAreasUnlessUserDataIsKept(bool $keepUserData, bool $tableExists, int $drops): void
    {
        $schema = $this->createMock(AbstractSchemaManager::class);
        $schema->expects($this->atMost(1))->method('tablesExist')->with(['shopbite_delivery_area'])->willReturn($tableExists);
        $schema->expects($this->exactly($drops))->method('dropTable')->with('shopbite_delivery_area');
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($schema);
        $connection->method('fetchOne')->willReturn(MinuteDeliveryTimes::TABLE);
        $connection->method('fetchAllAssociative')->willReturn([]);

        $repository = $this->createStub(EntityRepository::class);
        $container = new Container();
        $container->set(Connection::class, $connection);
        $container->set(CustomFieldsInstaller::class, new CustomFieldsInstaller($repository, $repository));
        $container->set(OrderPrinterRoleInstaller::class, new OrderPrinterRoleInstaller($repository));
        $container->set(StaffRoleInstaller::class, new StaffRoleInstaller($repository));
        $plugin = new ShopBitePlugin(true, __DIR__);
        $plugin->setContainer($container);

        $plugin->uninstall(new UninstallContext($plugin, Context::createDefaultContext(), '6.7.16.1', '1.12.0', $this->createStub(MigrationCollection::class), $keepUserData));
    }
}
