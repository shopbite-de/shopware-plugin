<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Expiry;

use Psr\Clock\ClockInterface;
use ShopBite\Reservation\BookWork;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationStates;
use ShopBite\Reservation\ReservationStore;
use Shopware\Core\Framework\Context;
use Symfony\Component\Clock\NativeClock;

/**
 * Stores the state `expired` for requests whose hold time is over, for the state history and for
 * whoever reads the state in Shopware. The plugin itself compares the stored end of the hold time on
 * every read, so it makes no difference to it when this runs. The revision stays (ReservationSteps).
 */
final readonly class RequestExpiry
{
    /** Small, because the staff waits for the same lock. */
    private const int BATCH = 20;

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private ReservationStore $store, private BookWork $work, private ClockInterface $clock = new NativeClock())
    {
    }

    public function run(): void
    {
        $context = Context::createCLIContext();
        $busy = null;
        foreach ($this->store->salesChannelIds() as $salesChannelId) {
            try {
                do {
                    $expired = $this->work->run($salesChannelId, function () use ($salesChannelId, $context): int {
                        $ids = $this->store->idsToExpire($salesChannelId, $this->clock->now(), self::BATCH);
                        foreach ($ids as $id) {
                            $this->work->transition($id, ReservationStates::ACTION_EXPIRE, $context);
                        }

                        return \count($ids);
                    }, $context);
                } while ($expired === self::BATCH);
            } catch (ReservationRefused $exception) {
                // One busy restaurant does not keep the others.
                $busy = $exception;
            }
        }
        if ($busy !== null) {
            throw $busy;
        }
    }
}
