<?php

declare(strict_types=1);

namespace ShopBite\Migration;

use Doctrine\DBAL\Connection;
use ShopBite\Reservation\ReservationStates;
use Shopware\Core\Framework\Migration\AddColumnTrait;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Migration\Traits\StateMachineMigration;
use Shopware\Core\Migration\Traits\StateMachineMigrationTrait;

/**
 * Table requests by guests: what the restaurant sets for them, the end of the hold time, and the
 * states and transitions, for shops that have the state machine already. Shopware's importer skips
 * those that exist: in new shops Migration1798502401ReservationStateMachine has created them.
 *
 * The defaults are those of ReservationSettings, for the rows that are there.
 *
 * @psalm-api registered by Shopware's migration collection
 */
final class Migration1798675200ReservationRequests extends MigrationStep
{
    use AddColumnTrait;
    use StateMachineMigrationTrait;

    #[\Override]
    public function getCreationTimestamp(): int
    {
        return 1798675200;
    }

    /**
     * @psalm-suppress InternalClass, InternalMethod Shopware's importer takes nothing else
     * @psalm-suppress InvalidArgument up to 6.7.3 its doc type of a state lacks the names that its own state() returns
     */
    #[\Override]
    public function update(Connection $connection): void
    {
        foreach (['minimum_notice_minutes' => '120', 'days_ahead' => '60', 'last_arrival_minutes' => '60', 'largest_online_group' => '9', 'hold_minutes' => '120'] as $column => $default) {
            $this->addColumn($connection, 'shopbite_reservation_settings', $column, 'SMALLINT UNSIGNED', false, $default);
        }
        $this->addColumn($connection, 'shopbite_reservation', 'is_online', 'TINYINT(1)', false, '0');
        $this->addColumn($connection, 'shopbite_reservation', 'hold_until', 'DATETIME(3)');
        $this->addColumn($connection, 'shopbite_reservation', 'cancelled_by', 'VARCHAR(8)');
        if (!$this->indexExists($connection, 'shopbite_reservation', 'idx.shopbite_reservation.hold_until')) {
            $connection->executeStatement('ALTER TABLE `shopbite_reservation` ADD INDEX `idx.shopbite_reservation.hold_until` (`sales_channel_id`, `hold_until`)');
        }

        $states = [ReservationStates::REQUESTED, ReservationStates::DECLINED, ReservationStates::EXPIRED];
        $this->import(new StateMachineMigration(
            ReservationStates::MACHINE,
            'Tischreservierung',
            'Table reservation',
            array_map(static fn (string $state): array => StateMachineMigration::state($state, ...ReservationStates::NAMES[$state]), $states),
            array_map(static fn (array $transition): array => StateMachineMigration::transition(...$transition), ReservationStates::REQUEST_TRANSITIONS),
        ), $connection);
    }
}
