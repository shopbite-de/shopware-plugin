<?php

declare(strict_types=1);

namespace ShopBite\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Table reservations, see src/Reservation. `shopbite_reservation_settings` holds one row per
 * sales channel that uses them; it is locked for everything that takes a table.
 *
 * @psalm-api registered by Shopware's migration collection
 */
final class Migration1798502400CreateReservationTables extends MigrationStep
{
    #[\Override]
    public function getCreationTimestamp(): int
    {
        return 1798502400;
    }

    #[\Override]
    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `shopbite_reservation_settings` (
                `sales_channel_id` BINARY(16) NOT NULL,
                `mode` VARCHAR(16) NOT NULL,
                `durations` JSON NOT NULL,
                `delete_after_days` SMALLINT UNSIGNED NOT NULL,
                `tables_revision` INT UNSIGNED NOT NULL DEFAULT 0,
                `last_deletion_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`sales_channel_id`),
                CONSTRAINT `json.shopbite_reservation_settings.durations` CHECK (JSON_VALID(`durations`)),
                CONSTRAINT `fk.shopbite_reservation_settings.sales_channel_id` FOREIGN KEY (`sales_channel_id`) REFERENCES `sales_channel` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `shopbite_reservation_room` (
                `id` BINARY(16) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `name` VARCHAR(64) NOT NULL,
                `position` INT UNSIGNED NOT NULL,
                `active` TINYINT(1) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                KEY `fk.shopbite_reservation_room.sales_channel_id` (`sales_channel_id`),
                CONSTRAINT `fk.shopbite_reservation_room.sales_channel_id` FOREIGN KEY (`sales_channel_id`) REFERENCES `sales_channel` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `shopbite_reservation_table` (
                `id` BINARY(16) NOT NULL,
                `room_id` BINARY(16) NOT NULL,
                `name` VARCHAR(64) NOT NULL,
                `min_people` SMALLINT UNSIGNED NOT NULL,
                `max_people` SMALLINT UNSIGNED NOT NULL,
                `position` INT UNSIGNED NOT NULL,
                `active` TINYINT(1) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                KEY `fk.shopbite_reservation_table.room_id` (`room_id`),
                CONSTRAINT `fk.shopbite_reservation_table.room_id` FOREIGN KEY (`room_id`) REFERENCES `shopbite_reservation_room` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `shopbite_reservation` (
                `id` BINARY(16) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `state_id` BINARY(16) NOT NULL,
                `attempt_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `revision` INT UNSIGNED NOT NULL,
                `last_step` VARCHAR(16) NULL,
                `day` DATE NOT NULL,
                `starts_at` DATETIME(3) NOT NULL,
                `ends_at` DATETIME(3) NOT NULL,
                `freed_at` DATETIME(3) NULL,
                `cancelled_at` DATETIME(3) NULL,
                `people` SMALLINT UNSIGNED NOT NULL,
                `name` VARCHAR(100) NOT NULL,
                `phone` VARCHAR(40) NULL,
                `note` VARCHAR(200) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.shopbite_reservation.attempt` (`sales_channel_id`, `attempt_id`),
                KEY `idx.shopbite_reservation.day` (`sales_channel_id`, `day`),
                KEY `idx.shopbite_reservation.starts_at` (`sales_channel_id`, `starts_at`),
                KEY `fk.shopbite_reservation.state_id` (`state_id`),
                CONSTRAINT `fk.shopbite_reservation.sales_channel_id` FOREIGN KEY (`sales_channel_id`) REFERENCES `sales_channel` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk.shopbite_reservation.state_id` FOREIGN KEY (`state_id`) REFERENCES `state_machine_state` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `shopbite_reservation_table_assignment` (
                `reservation_id` BINARY(16) NOT NULL,
                `table_id` BINARY(16) NOT NULL,
                PRIMARY KEY (`reservation_id`, `table_id`),
                KEY `fk.shopbite_reservation_table_assignment.table_id` (`table_id`),
                CONSTRAINT `fk.shopbite_reservation_table_assignment.reservation_id` FOREIGN KEY (`reservation_id`) REFERENCES `shopbite_reservation` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk.shopbite_reservation_table_assignment.table_id` FOREIGN KEY (`table_id`) REFERENCES `shopbite_reservation_table` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }
}
