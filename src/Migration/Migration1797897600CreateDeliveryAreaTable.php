<?php

declare(strict_types=1);

namespace ShopBite\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * A new, empty table only: nothing existing is locked or changed.
 *
 * @psalm-api
 */
final class Migration1797897600CreateDeliveryAreaTable extends MigrationStep
{
    #[\Override]
    public function getCreationTimestamp(): int
    {
        return 1797897600;
    }

    #[\Override]
    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `shopbite_delivery_area` (
                `id` BINARY(16) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `name` VARCHAR(255) NOT NULL,
                `active` TINYINT(1) NOT NULL DEFAULT 1,
                `position` INT(11) NOT NULL DEFAULT 0,
                `postal_codes` JSON NOT NULL,
                `minimum_order_value` DOUBLE NOT NULL DEFAULT 0,
                `delivery_fee` DOUBLE NOT NULL DEFAULT 0,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                KEY `fk.shopbite_delivery_area.sales_channel_id` (`sales_channel_id`),
                CONSTRAINT `fk.shopbite_delivery_area.sales_channel_id` FOREIGN KEY (`sales_channel_id`) REFERENCES `sales_channel` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    #[\Override]
    public function updateDestructive(Connection $connection): void
    {
    }
}
