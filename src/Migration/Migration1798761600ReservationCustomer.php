<?php

declare(strict_types=1);

namespace ShopBite\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\AddColumnTrait;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The customer who was logged in when asking for a table. Reservations that are there have none. Who
 * deletes the account deletes the link, the reservation stays until its deletion period is over.
 *
 * Every part is looked for on its own, for a first run that broke off.
 *
 * @psalm-api registered by Shopware's migration collection
 */
final class Migration1798761600ReservationCustomer extends MigrationStep
{
    use AddColumnTrait;

    private const string FOREIGN_KEY = 'fk.shopbite_reservation.customer_id';
    private const string INDEX = 'idx.shopbite_reservation.customer';

    #[\Override]
    public function getCreationTimestamp(): int
    {
        return 1798761600;
    }

    #[\Override]
    public function update(Connection $connection): void
    {
        $this->addColumn($connection, 'shopbite_reservation', 'customer_id', 'BINARY(16)');
        if (!$this->indexExists($connection, 'shopbite_reservation', self::INDEX)) {
            $connection->executeStatement('ALTER TABLE `shopbite_reservation` ADD INDEX `' . self::INDEX . '` (`customer_id`, `sales_channel_id`, `starts_at`)');
        }
        $hasForeignKey = $connection->fetchOne(
            "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'shopbite_reservation' AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND CONSTRAINT_NAME = :name",
            ['name' => self::FOREIGN_KEY],
        );
        if ($hasForeignKey === false) {
            $connection->executeStatement(
                'ALTER TABLE `shopbite_reservation` ADD CONSTRAINT `' . self::FOREIGN_KEY . '` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE SET NULL ON UPDATE CASCADE',
            );
        }
    }
}
