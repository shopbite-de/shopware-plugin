<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use function Psl\Type\shape;
use function Psl\Type\string;

use WebPush\Base64Url;

/**
 * The key pair of each restaurant. Derived from the secret of the shop (`APP_SECRET`) like the codes
 * of the reservations (GuestCode) and stored nowhere: what is not in the database is in no Admin API,
 * no export and no backup, needs no setup and is not made before it is used.
 *
 * With a new APP_SECRET every key is another one. The push services then refuse messages to older
 * subscriptions, so these count as gone: PushStore keeps the fingerprint of the key with them.
 */
final readonly class PushKeys
{
    /** The order of P-256: a private key is a number from 1 to one less. */
    private const string ORDER = 'ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551';

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(#[\SensitiveParameter] private string $secret)
    {
    }

    public function of(string $salesChannelId): PushKey
    {
        $number = $this->number($salesChannelId);
        $key = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'd' => $number]]);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false) {
            throw new \RuntimeException('OpenSSL cannot make a key of the curve P-256.');
        }
        $point = shape(['x' => string(), 'y' => string()], true)->coerce($details['ec'] ?? null);
        $public = "\4" . str_pad($point['x'], 32, "\0", \STR_PAD_LEFT) . str_pad($point['y'], 32, "\0", \STR_PAD_LEFT);

        return new PushKey(Base64Url::encode($public), Base64Url::encode($number));
    }

    /**
     * The name of a reservation for its devices: in the answer of the routes and in each message. It
     * opens nothing, and nobody can tell the reservation from it.
     */
    public function reference(string $reservationId): string
    {
        return $this->name('reference', $reservationId);
    }

    /**
     * For the push service: a message replaces one that waits with the same topic (table in PushPlan).
     */
    public function topic(string $reservationId, PushKind $kind): string
    {
        return $this->name(\in_array($kind, PushKind::REMINDERS, true) ? 'reminder' : 'answer', $reservationId);
    }

    private function name(string $use, string $reservationId): string
    {
        return substr(Base64Url::encode(hash_hmac('sha256', 'shopbite_reservation_push_' . $use . $reservationId, $this->secret(), true)), 0, 32);
    }

    private function number(string $salesChannelId): string
    {
        // One of 2^32 tries is no key of the curve.
        for ($try = 0; ; ++$try) {
            $number = hash_hkdf('sha256', $this->secret(), 32, 'shopbite_reservation_push_key' . $salesChannelId . $try);
            if (bin2hex($number) < self::ORDER && trim($number, "\0") !== '') {
                return $number;
            }
        }
    }

    private function secret(): string
    {
        return $this->secret === '' ? throw new \LogicException('Messages to guests need the secret of the shop (APP_SECRET).') : $this->secret;
    }
}
