<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use Doctrine\DBAL\Connection;

/**
 * Uninstall without "keep user data": removes the reservations (guest data), their history and the
 * state machine. Runs again without harm, also when the plugin was never migrated.
 */
final class ReservationRemoval
{
    public static function run(Connection $connection): void
    {
        foreach (['push_message', 'push_subscription', 'table_assignment', 'table', 'room', 'settings'] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS shopbite_reservation_' . $table);
        }
        $connection->executeStatement('DROP TABLE IF EXISTS shopbite_reservation');

        $machine = ['machine' => ReservationStates::MACHINE];
        foreach (['state_machine_history', 'state_machine_transition'] as $table) {
            $connection->executeStatement(
                'DELETE entry FROM ' . $table . ' entry INNER JOIN state_machine m ON m.id = entry.state_machine_id WHERE m.technical_name = :machine',
                $machine,
            );
        }
        // The machine points to its first state, which keeps the states from being deleted.
        $connection->executeStatement('UPDATE state_machine SET initial_state_id = NULL WHERE technical_name = :machine', $machine);
        $connection->executeStatement('DELETE s FROM state_machine_state s INNER JOIN state_machine m ON m.id = s.state_machine_id WHERE m.technical_name = :machine', $machine);
        $connection->executeStatement('DELETE FROM state_machine WHERE technical_name = :machine', $machine);
    }
}
