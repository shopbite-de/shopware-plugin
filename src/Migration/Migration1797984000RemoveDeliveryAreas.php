<?php

declare(strict_types=1);

namespace ShopBite\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Removes the delivery areas of 1.14.0: privileges, setting and table (created by
 * Migration1797897600CreateDeliveryAreaTable, which stays because it is released, so a fresh
 * install creates the table and drops it here). Everything happens in update(): installing and
 * updating a plugin never runs updateDestructive(). Running it again changes nothing.
 *
 * @psalm-api registered by Shopware's migration collection
 */
final class Migration1797984000RemoveDeliveryAreas extends MigrationStep
{
    private const string TABLE = 'shopbite_delivery_area';

    private const string SETTING = 'ShopBitePlugin.config.deliveryAreasEnabled';

    #[\Override]
    public function getCreationTimestamp(): int
    {
        return 1797984000;
    }

    #[\Override]
    public function update(Connection $connection): void
    {
        $this->removePrivileges($connection);
        $connection->executeStatement('DELETE FROM system_config WHERE configuration_key = :key', ['key' => self::SETTING]);
        $this->dropTableIfExists($connection, self::TABLE);
    }

    /**
     * From every role: the plugin's own ones and those a shop gave the privileges by hand.
     */
    private function removePrivileges(Connection $connection): void
    {
        foreach ($connection->fetchAllKeyValue('SELECT LOWER(HEX(id)), privileges FROM acl_role') as $id => $json) {
            $privileges = \is_string($json) ? json_decode($json, true) : null;
            if (!\is_array($privileges)) {
                continue;
            }
            $remaining = array_filter(
                $privileges,
                static fn (mixed $privilege): bool => !\is_string($privilege) || !str_starts_with($privilege, self::TABLE . ':'),
            );
            if ($remaining === $privileges) {
                continue;
            }
            $connection->executeStatement(
                'UPDATE acl_role SET privileges = :privileges, updated_at = :now WHERE id = UNHEX(:id)',
                [
                    'privileges' => json_encode(array_values($remaining), \JSON_THROW_ON_ERROR),
                    'now' => new \DateTimeImmutable()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                    'id' => (string) $id,
                ],
            );
        }
    }
}
