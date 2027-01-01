<?php

declare(strict_types=1);

namespace ShopBite\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\AddColumnTrait;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Messages to guests about their table: the setting (off), the devices that have subscribed for a
 * reservation, and what is planned for each. Everything goes with its reservation.
 *
 * Every part is looked for on its own, for a first run that broke off.
 *
 * @psalm-api registered by Shopware's migration collection
 */
final class Migration1798848000ReservationPush extends MigrationStep
{
    use AddColumnTrait;

    #[\Override]
    public function getCreationTimestamp(): int
    {
        return 1798848000;
    }

    #[\Override]
    public function update(Connection $connection): void
    {
        $this->addColumn($connection, 'shopbite_reservation_settings', 'guest_push', 'TINYINT(1)', false, '0');
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `shopbite_reservation_push_subscription` (
                `id` BINARY(16) NOT NULL,
                `reservation_id` BINARY(16) NOT NULL,
                `endpoint_hash` BINARY(32) NOT NULL,
                `endpoint` VARCHAR(2048) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `p256dh` BINARY(65) NOT NULL,
                `auth` BINARY(16) NOT NULL,
                `language` VARCHAR(5) NOT NULL,
                `key_fingerprint` BINARY(8) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.shopbite_reservation_push_subscription.device` (`reservation_id`, `endpoint_hash`),
                CONSTRAINT `fk.shopbite_reservation_push_subscription.reservation_id` FOREIGN KEY (`reservation_id`)
                    REFERENCES `shopbite_reservation` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `shopbite_reservation_push_message` (
                `id` BINARY(16) NOT NULL,
                `subscription_id` BINARY(16) NOT NULL,
                `kind` VARCHAR(16) NOT NULL,
                `occasion` BIGINT UNSIGNED NOT NULL,
                `starts_at` DATETIME(3) NOT NULL,
                `due_at` DATETIME(3) NOT NULL,
                `valid_until` DATETIME(3) NOT NULL,
                `claimed_at` DATETIME(3) NULL,
                `attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.shopbite_reservation_push_message.once` (`subscription_id`, `kind`, `occasion`),
                KEY `idx.shopbite_reservation_push_message.due` (`claimed_at`, `due_at`),
                CONSTRAINT `fk.shopbite_reservation_push_message.subscription_id` FOREIGN KEY (`subscription_id`)
                    REFERENCES `shopbite_reservation_push_subscription` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }
}
