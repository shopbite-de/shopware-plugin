<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationStore;
use ShopBite\Reservation\RestaurantCalendar;
use Symfony\Component\Clock\NativeClock;

/**
 * Sends one planned message, by the table "due" in PushPlan. Runs in a worker. What it reads and
 * writes is done under the lock of the book, for a few milliseconds, so it never changes a row that a
 * step of the staff is just reading. The push service is asked outside of it.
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
        $salesChannelId = $this->store->salesChannelId($messageId);
        $timeZone = $salesChannelId === null ? null : $this->calendar->timeZone($salesChannelId);
        if ($salesChannelId === null || $timeZone === null) {
            return;
        }
        $key = $this->keys->of($salesChannelId);

        try {
            $job = $this->book->locked($salesChannelId, fn (): ?PushJob => $this->take($messageId, $key));
        } catch (ReservationRefused) {
            // Busy. It is still open, and the scheduled task comes back to it.
            return;
        }
        if ($job === null) {
            return;
        }

        $validUntil = \in_array($job->kind, PushKind::REMINDERS, true) ? $job->validUntil : $job->startsAt;
        $answer = $this->service->send($job, $key, $this->payload($job, $timeZone), $validUntil, $this->keys->topic($job->reservationId, $job->kind), $this->store->shopUrl($salesChannelId) ?? self::CONTACT);
        if ($answer->isAccepted()) {
            return;
        }
        if ($answer->isGone()) {
            $this->write($salesChannelId, fn () => $this->store->remove([$job->subscriptionId]));

            return;
        }
        $now = $this->clock->now();
        $wait = $answer->waitSeconds($now, $job->attempts);
        $again = $wait === null ? null : $now->modify('+' . $wait . ' seconds');
        if ($wait !== null && $again !== null && $again < $validUntil && $this->write($salesChannelId, fn () => $this->store->open($messageId, $again))) {
            $this->messages->wake([$messageId], $wait);

            return;
        }
        // A refusal stays until somebody changes something, and a shop may log errors only.
        $this->logger->log($answer->isRefused() ? LogLevel::ERROR : LogLevel::WARNING, 'A message to a guest about a table was not accepted by the push service.', [
            'service' => PushEndpoint::service($job->endpoint),
            'status' => $answer->status,
            'salesChannelId' => $salesChannelId,
        ]);
    }

    /**
     * The message, if it is to be sent now. From here on no other worker sends it.
     */
    private function take(string $messageId, PushKey $key): ?PushJob
    {
        $now = $this->clock->now();
        if (!$this->store->claim($messageId, $now)) {
            return null;
        }
        $job = $this->store->job($messageId, $now);
        if ($job === null || !PushPlan::isStillRight($job->kind, $job->plannedFor, $job->validUntil, $job->state, $job->startsAt, $now)) {
            $this->store->drop($messageId);

            return null;
        }
        if ($job->keyFingerprint !== $key->fingerprint()) {
            $this->store->remove([$job->subscriptionId]);

            return null;
        }
        if ($job->plannedFor->getTimestamp() !== $job->startsAt->getTimestamp()) {
            $this->store->noteStart($messageId, $job->startsAt);
        }

        return $job;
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
            'sentAt' => (int) $this->clock->now()->format('Uv'),
        ], \JSON_THROW_ON_ERROR);
    }

    /**
     * What the push service has said. Lost while the book is busy: the message stays claimed and is not
     * sent a second time, a device that is gone is deleted with the next message or after the visit.
     *
     * @param \Closure(): void $write
     */
    private function write(string $salesChannelId, \Closure $write): bool
    {
        try {
            $this->book->locked($salesChannelId, $write);
        } catch (ReservationRefused) {
            return false;
        }

        return true;
    }
}
