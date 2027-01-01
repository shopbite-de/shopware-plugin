<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Psr\Clock\ClockInterface;
use ShopBite\Reservation\Guest\GuestDesk;
use ShopBite\Reservation\Guest\GuestKey;
use ShopBite\Reservation\Guest\GuestLimits;
use ShopBite\Reservation\Reservation;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationSettings;
use ShopBite\Reservation\ReservationSteps;
use ShopBite\Reservation\ReservationStore;
use ShopBite\Reservation\RestaurantCalendar;
use ShopBite\Reservation\StepDecision;
use Symfony\Component\Clock\NativeClock;

/**
 * A guest switches messages about one table on and off for one device. Whose table it is decides
 * GuestDesk, as for reading and cancelling. Answers are arrays in the shape of the README.
 *
 * To subscribe, first match, top down:
 *
 * | the request                                      | answer                                            |
 * | ------------------------------------------------ | ------------------------------------------------- |
 * | the reservations, or the messages, are off       | 409 off                                           |
 * | the browser has subscribed with another key      | 409 with the present key                          |
 * | the key of the guest does not open the table     | 404                                               |
 * | cancelled, declined, or the visit has begun      | 409 with the reservation: nothing will be said    |
 * | the device is stored like this                   | the same as the first time, nothing is written    |
 * | the client has sent too many (GuestLimits)       | 429                                               |
 * | a sixth device                                   | stored, the one that was heard of least recently goes |
 * | under the lock all of it again                   | as above                                          |
 *
 * To unsubscribe is possible in every state, also of a device that is not subscribed.
 */
final readonly class GuestDevices
{
    public const int MAX_DEVICES = 5;

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(
        private ReservationStore $book,
        private RestaurantCalendar $calendar,
        private GuestDesk $desk,
        private GuestLimits $limits,
        private PushStore $store,
        private PushKeys $keys,
        private GuestMessages $messages,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * What a browser needs to subscribe, or null when there are no messages. Like GuestDesk::form() it
     * must not fail while an update has not created the tables yet.
     *
     * @return array{publicKey: string}|null
     */
    public function form(string $salesChannelId): ?array
    {
        try {
            return $this->book->settings($salesChannelId)->sendsPush() ? ['publicKey' => $this->keys->of($salesChannelId)->public] : null;
        } catch (TableNotFoundException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $salesChannelId, GuestKey $guest, #[\SensitiveParameter] string $endpoint): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $now = $this->clock->now();
        $reservation = $this->desk->theirs($salesChannelId, $guest, $settings, $now);
        $subscription = $this->store->subscription($reservation->id, $endpoint, $this->keys->of($salesChannelId)->fingerprint());

        return $this->answer($salesChannelId, $guest, $reservation, $subscription['isCurrent'] ?? false, $now);
    }

    /**
     * @return array<string, mixed>
     */
    public function subscribe(string $salesChannelId, GuestKey $guest, PushDevice $device, ?string $address): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $key = $this->keys->of($salesChannelId);
        if ($device->restaurantKey !== $key->public) {
            throw new ReservationRefused(ReservationRefused::PUSH_KEY_CHANGED, ['publicKey' => $key->public]);
        }
        $now = $this->clock->now();
        // Without the lock first, as for a cancellation: a page that subscribes again changes nothing.
        $reservation = $this->open($salesChannelId, $guest, $settings, $now);
        if ($this->store->subscription($reservation->id, $device->endpoint, $key->fingerprint(), $device)['isSame'] ?? false) {
            return $this->answer($salesChannelId, $guest, $reservation, true, $now);
        }
        $this->limits->subscribe($address);

        $reservation = $this->book->locked($salesChannelId, function (ReservationSettings $settings) use ($salesChannelId, $guest, $device, $key): Reservation {
            self::assertOn($settings);
            $now = $this->clock->now();
            $reservation = $this->open($salesChannelId, $guest, $settings, $now);
            $id = $this->store->subscription($reservation->id, $device->endpoint, $key->fingerprint())['id'] ?? null;
            if ($id === null) {
                $this->store->remove(\array_slice($this->store->subscriptionIds($reservation->id), self::MAX_DEVICES - 1));
            }
            $id = $this->store->save($reservation->id, $id, $device, $key->fingerprint(), $now);
            $this->messages->afterSubscription($id, $reservation, $this->timeZone($salesChannelId), $now);

            return $reservation;
        });

        return $this->answer($salesChannelId, $guest, $reservation, true, $now);
    }

    /**
     * @return array<string, mixed>
     */
    public function unsubscribe(string $salesChannelId, GuestKey $guest, #[\SensitiveParameter] string $endpoint): array
    {
        $settings = $this->settingsWhenOn($salesChannelId);
        $now = $this->clock->now();
        $reservation = $this->desk->theirs($salesChannelId, $guest, $settings, $now);
        $fingerprint = $this->keys->of($salesChannelId)->fingerprint();
        if ($this->store->subscription($reservation->id, $endpoint, $fingerprint) !== null) {
            $this->book->locked($salesChannelId, function () use ($reservation, $endpoint, $fingerprint): void {
                $subscription = $this->store->subscription($reservation->id, $endpoint, $fingerprint);
                $this->store->remove($subscription === null ? [] : [$subscription['id']]);
            });
        }

        return $this->answer($salesChannelId, $guest, $reservation, false, $now);
    }

    /**
     * The reservation, while there can be something to say: as long as its guest can cancel it.
     */
    private function open(string $salesChannelId, GuestKey $guest, ReservationSettings $settings, \DateTimeImmutable $now): Reservation
    {
        $reservation = $this->desk->theirs($salesChannelId, $guest, $settings, $now);

        return ReservationSteps::guestCancels($reservation, $now) === StepDecision::Apply
            ? $reservation
            : throw new ReservationRefused(ReservationRefused::STEP_NOT_POSSIBLE, ['reservation' => $this->desk->show($reservation, $guest, $this->timeZone($salesChannelId), $now)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(string $salesChannelId, GuestKey $guest, Reservation $reservation, bool $isSubscribed, \DateTimeImmutable $now): array
    {
        return [
            'subscribed' => $isSubscribed,
            'reference' => $this->keys->reference($reservation->id),
            'reservation' => $this->desk->show($reservation, $guest, $this->timeZone($salesChannelId), $now),
        ];
    }

    private function timeZone(string $salesChannelId): \DateTimeZone
    {
        return $this->calendar->timeZone($salesChannelId) ?? throw new ReservationRefused(ReservationRefused::CHANNEL_NOT_FOUND);
    }

    private function settingsWhenOn(string $salesChannelId): ReservationSettings
    {
        $settings = $this->book->settings($salesChannelId);
        self::assertOn($settings);

        return $settings;
    }

    private static function assertOn(ReservationSettings $settings): void
    {
        if (!$settings->sendsPush()) {
            throw new ReservationRefused($settings->isOn() ? ReservationRefused::PUSH_OFF : ReservationRefused::OFF);
        }
    }
}
