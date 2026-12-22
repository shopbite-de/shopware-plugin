<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Migration\Migration1797897600CreateDeliveryAreaTable;
use ShopBite\Migration\Migration1797984000RemoveDeliveryAreas;

#[CoversClass(Migration1797897600CreateDeliveryAreaTable::class)]
#[CoversClass(Migration1797984000RemoveDeliveryAreas::class)]
class Migration1797984000RemoveDeliveryAreasTest extends TestCase
{
    private const string MANAGEMENT = '0190000000007000800000000000e001';

    private const string CUSTOM = '0190000000007000800000000000e002';

    /** @var list<array{string, array<string, mixed>}> */
    private array $statements = [];

    public function testRunsAfterTheMigrationThatCreatesTheTable(): void
    {
        $create = new Migration1797897600CreateDeliveryAreaTable();
        $remove = new Migration1797984000RemoveDeliveryAreas();

        $this->assertGreaterThan($create->getCreationTimestamp(), $remove->getCreationTimestamp());
        $this->assertStringContainsString((string) $remove->getCreationTimestamp(), Migration1797984000RemoveDeliveryAreas::class);

        $connection = $this->connection([]);
        $create->update($connection);
        $remove->update($connection);

        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `shopbite_delivery_area`', $this->statements[0][0]);
        $this->assertSame('DROP TABLE IF EXISTS `shopbite_delivery_area`', $this->statements[\count($this->statements) - 1][0]);
    }

    public function testRemovesTheSettingOfEverySalesChannelAndTheTable(): void
    {
        new Migration1797984000RemoveDeliveryAreas()->update($this->connection([]));

        $this->assertSame([
            ['DELETE FROM system_config WHERE configuration_key = :key', ['key' => 'ShopBitePlugin.config.deliveryAreasEnabled']],
            ['DROP TABLE IF EXISTS `shopbite_delivery_area`', []],
        ], $this->statements);
    }

    public function testRemovesThePrivilegesFromEveryRoleThatHasThem(): void
    {
        new Migration1797984000RemoveDeliveryAreas()->update($this->connection([
            self::MANAGEMENT => '["shopbite_business_hour:read","shopbite_delivery_area:create","shopbite_delivery_area:read","shopbite_holiday:read"]',
            self::CUSTOM => '["shopbite_delivery_area:read"]',
            '0190000000007000800000000000e003' => '["order:read"]',
            '0190000000007000800000000000e004' => '[]',
            '0190000000007000800000000000e005' => 'no json',
        ]));

        $updates = [];
        foreach ($this->statements as [$sql, $parameters]) {
            if (str_starts_with($sql, 'UPDATE acl_role')) {
                $updates[$parameters['id']] = $parameters['privileges'];
            }
        }
        $this->assertSame([
            self::MANAGEMENT => '["shopbite_business_hour:read","shopbite_holiday:read"]',
            self::CUSTOM => '[]',
        ], $updates);
    }

    /**
     * @param array<string, string> $roles privileges as stored, by role id
     */
    private function connection(array $roles): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn($roles);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $parameters = []): int {
            $this->statements[] = [trim($sql), $parameters];

            return 1;
        });

        return $connection;
    }
}
