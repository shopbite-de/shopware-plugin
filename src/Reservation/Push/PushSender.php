<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationStore;
use ShopBite\Reservation\RestaurantCalendar;
use Symfony\Component\Clock\NativeClock;

/**
 * Sends one planned message, by the second table in PushPlan. Runs in a worker, outside every
 * transaction and lock.
 */
final readonly class PushSender
{
    /** Who sends it, when the shop has no https address: a shop on somebody's computer. */
    private const string CONTACT = 'https://github.com/shopbite-de/shopware-plugin';

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(
        private PushStore $store,
        private ReservationStore $book,
        private RestaurantCalendar $calendar,
        private PushKeys $keys,
        private PushService $service,
        private GuestMessages $messages,
        private LoggerInterface $logger,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    public function send(string $messageId): void
    {
        $now = $this->clock->now();
        // First of all: from here on no other worker sends it, and the reservation is read after it.
        if (!$this->store->claim($messageId, $now)) {
            return;
        }
        $job = $this->store->job($messageId, $now);
        $timeZone = $job === null ? null : $this->calendar->timeZone($job->salesChannelId);
        if ($job === null || $timeZone === null || !PushPlan::isStillRight($job->kind, $job->plannedFor, $job->validUntil, $job->state, $job->startsAt, $now)) {
            $this->store->drop($messageId);

            return;
        }
        $key = $this->keys->of($job->salesChannelId);
        if ($job->keyFingerprint !== $key->fingerprint()) {
            $this->forget($job);

            return;
        }

        $validUntil = \in_array($job->kind, PushKind::REMINDERS, true) ? $job->validUntil : $job->startsAt;
        $answer = $this->service->send($job, $key, $this->payload($job, $timeZone), $validUntil, $this->keys->reference($job->reservationId), $this->store->shopUrl($job->salesChannelId) ?? self::CONTACT);
        if ($answer->isAccepted()) {
            return;
        }
        if ($answer->isGone()) {
            $this->forget($job);

            return;
        }
        $wait = $job->attempts < PushPlan::MAX_ATTEMPTS ? $answer->waitSeconds($now) : null;
        $again = $wait === null ? null : $this->clock->now()->modify('+' . $wait . ' seconds');
        if ($wait !== null && $again !== null && $again < $validUntil) {
            $this->store->open($messageId, $again);
            $this->messages->wake([$messageId], $wait);

            return;
        }
        $this->logger->warning('A message to a guest about a table was not accepted by the push service.', [
            'service' => PushEndpoint::service($job->endpoint),
            'status' => $answer->status,
            'salesChannelId' => $job->salesChannelId,
        ]);
    }

    /**
     * What the service worker gets; the contract is in the README. Day and time are those on the clock
     * of the restaurant. No name, no number, and not the code: it is shown on a locked screen and kept
     * by the browser.
     */
    private function payload(PushJob $job, \DateTimeZone $timeZone): string
    {
        $local = $job->startsAt->setTimezone($timeZone);

        return json_encode([
            'version' => 1,
            'kind' => $job->kind->value,
            'state' => $job->state,
            'date' => $local->format('Y-m-d'),
            'time' => $local->format('H:i'),
            'language' => $job->language,
            'reference' => $this->keys->reference($job->reservationId),
        ], \JSON_THROW_ON_ERROR);
    }

    /**
     * Under the lock of the book, see PushStore. While that is busy it stays until the next message.
     */
    private function forget(PushJob $job): void
    {
        try {
            $this->book->locked($job->salesChannelId, fn () => $this->store->remove([$job->subscriptionId]));
        } catch (ReservationRefused) {
            // Nothing is sent a second time: the message is claimed.
        }
    }
}
