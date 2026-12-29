<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Deletion;

use Psr\Clock\ClockInterface;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationSettings;
use ShopBite\Reservation\ReservationStore;
use Symfony\Component\Clock\NativeClock;

/**
 * Deletes every reservation past its deletion period with its tables and state history, in every
 * restaurant that has a book, also where the feature is switched off again. Notes the run for the
 * settings route only when everything of that restaurant is gone, so a failing deletion shows.
 */
final readonly class ReservationDeletion
{
    /** Small, because the staff waits for the same lock. */
    private const int BATCH = 200;

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private ReservationStore $store, private ClockInterface $clock = new NativeClock())
    {
    }

    public function run(): void
    {
        $busy = null;
        foreach ($this->store->salesChannelIds() as $salesChannelId) {
            try {
                $this->clean($salesChannelId);
            } catch (ReservationRefused $exception) {
                // One busy restaurant does not keep the guest data of the others.
                $busy = $exception;
            }
        }
        $this->store->deleteOrphanedHistory();
        if ($busy !== null) {
            throw $busy;
        }
    }

    private function clean(string $salesChannelId): void
    {
        do {
            $deleted = $this->store->locked($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId): int {
                $now = $this->clock->now();
                $count = $this->store->deleteEndedBefore($salesChannelId, $settings->keptSince($now), self::BATCH);
                if ($count < self::BATCH) {
                    $this->store->noteDeletion($salesChannelId, $now);
                }

                return $count;
            });
        } while ($deleted === self::BATCH);
    }
}
