<?php

declare(strict_types=1);

namespace ShopBite\Migration;

use Doctrine\DBAL\Connection;
use ShopBite\Reservation\ReservationStates;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Migration\Traits\StateMachineMigration;
use Shopware\Core\Migration\Traits\StateMachineMigrationTrait;

/**
 * States and transitions of a table reservation. Shopware's importer skips what exists, so it can
 * run again, and later states are added with a migration of their own.
 *
 * @psalm-api registered by Shopware's migration collection
 */
final class Migration1798502401ReservationStateMachine extends MigrationStep
{
    use StateMachineMigrationTrait;

    #[\Override]
    public function getCreationTimestamp(): int
    {
        return 1798502401;
    }

    /**
     * @psalm-suppress InternalClass, InternalMethod Shopware's importer takes nothing else
     * @psalm-suppress InvalidArgument up to 6.7.3 its doc type of a state lacks the names that its own state() returns
     */
    #[\Override]
    public function update(Connection $connection): void
    {
        $this->import(new StateMachineMigration(
            ReservationStates::MACHINE,
            'Tischreservierung',
            'Table reservation',
            [
                StateMachineMigration::state(ReservationStates::CONFIRMED, 'Bestätigt', 'Confirmed'),
                StateMachineMigration::state(ReservationStates::SEATED, 'Am Tisch', 'Seated'),
                StateMachineMigration::state(ReservationStates::NO_SHOW, 'Nicht erschienen', 'Not shown up'),
                StateMachineMigration::state(ReservationStates::CANCELLED, 'Storniert', 'Cancelled'),
            ],
            array_map(
                static fn (array $transition): array => StateMachineMigration::transition(...$transition),
                ReservationStates::TRANSITIONS,
            ),
            ReservationStates::CONFIRMED,
        ), $connection);
    }
}
