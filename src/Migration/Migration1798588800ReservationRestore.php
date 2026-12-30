<?php

declare(strict_types=1);

namespace ShopBite\Migration;

use Doctrine\DBAL\Connection;
use ShopBite\Reservation\ReservationStates;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Migration\Traits\StateMachineMigration;
use Shopware\Core\Migration\Traits\StateMachineMigrationTrait;

/**
 * The transition that takes back a cancellation, for shops that have the state machine of table
 * reservations already. Shopware's importer skips it where it exists: in new shops
 * Migration1798502401ReservationStateMachine has created it.
 *
 * @psalm-api registered by Shopware's migration collection
 */
final class Migration1798588800ReservationRestore extends MigrationStep
{
    use StateMachineMigrationTrait;

    #[\Override]
    public function getCreationTimestamp(): int
    {
        return 1798588800;
    }

    /**
     * @psalm-suppress InternalClass, InternalMethod Shopware's importer takes nothing else
     */
    #[\Override]
    public function update(Connection $connection): void
    {
        $this->import(new StateMachineMigration(
            ReservationStates::MACHINE,
            'Tischreservierung',
            'Table reservation',
            [],
            [StateMachineMigration::transition(ReservationStates::ACTION_RESTORE, ReservationStates::CANCELLED, ReservationStates::CONFIRMED)],
        ), $connection);
    }
}
