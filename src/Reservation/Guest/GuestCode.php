<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest;

/**
 * The code that opens a reservation without a login: its id and a signature with the secret of the
 * shop. Not stored anywhere, so nobody finds it in the database, and it can be made again for the
 * same reservation. Never write one into a log.
 */
final readonly class GuestCode
{
    private const int ID_BYTES = 16;
    private const int SIGNATURE_BYTES = 16;

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(#[\SensitiveParameter] private string $secret)
    {
    }

    public function of(string $reservationId): string
    {
        $id = (string) hex2bin($reservationId);

        return rtrim(strtr(base64_encode($id . $this->signature($id)), '+/', '-_'), '=');
    }

    /**
     * The id of the reservation, or null when the code is not one of this shop. Costs no query.
     */
    public function reservationId(#[\SensitiveParameter] string $code): ?string
    {
        $bytes = base64_decode(strtr($code, '-_', '+/'), true);
        if ($bytes === false || \strlen($bytes) !== self::ID_BYTES + self::SIGNATURE_BYTES) {
            return null;
        }
        $id = substr($bytes, 0, self::ID_BYTES);

        return hash_equals($this->signature($id), substr($bytes, self::ID_BYTES)) ? bin2hex($id) : null;
    }

    private function signature(string $id): string
    {
        if ($this->secret === '') {
            throw new \LogicException('Table requests by guests need the secret of the shop (APP_SECRET).');
        }

        return substr(hash_hmac('sha256', 'shopbite_reservation' . $id, $this->secret, true), 0, self::SIGNATURE_BYTES);
    }
}
