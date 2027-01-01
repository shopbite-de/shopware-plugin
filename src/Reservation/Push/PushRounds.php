<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Psr\Clock\ClockInterface;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationStore;
use Symfony\Component\Clock\NativeClock;

/**
 * Every few minutes: wakes the workers for the reminders whose moment has come and for what the queue
 * has lost, and deletes the subscriptions nobody needs any more. Only for restaurants that send
 * messages; the others have neither.
 */
final readonly class PushRounds
{
    /** More are for the next round. */
    private const int MAX_MESSAGES = 500;

    /** Small, because the staff waits for the same lock. */
    private const int BATCH = 200;

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private PushStore $store, private ReservationStore $book, private GuestMessages $messages, private ClockInterface $clock = new NativeClock())
    {
    }

    public function run(): void
    {
        foreach ($this->store->salesChannelIds() as $salesChannelId) {
            $this->messages->wake($this->store->dueIds($salesChannelId, $this->clock->now(), self::MAX_MESSAGES));
            $ended = $this->store->endedIds($salesChannelId, $this->clock->now(), self::BATCH);
            if ($ended === []) {
                continue;
            }

            try {
                // Once more under the lock: the staff may have moved the visit.
                $this->book->locked($salesChannelId, fn () => $this->store->remove($this->store->endedIds($salesChannelId, $this->clock->now(), self::BATCH)));
            } catch (ReservationRefused) {
                // Busy. The next round comes soon.
            }
        }
    }
}
