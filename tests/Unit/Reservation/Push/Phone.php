<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation\Push;

use ShopBite\Reservation\Push\PushDevice;
use ShopBite\Reservation\RequestFields;

/**
 * A browser with a subscription. Reads a message by RFC 8188 and RFC 8291 with OpenSSL only, so
 * nothing of the library that wrote it is asked.
 */
final readonly class Phone
{
    public string $publicKey;
    public string $auth;
    private \OpenSSLAsymmetricKey $key;

    /**
     * @param ?string $private 32 bytes, for the example of the RFC
     */
    public function __construct(public string $endpoint = 'https://fcm.googleapis.com/fcm/send/dQw4:abc-_1', ?string $private = null, ?string $auth = null)
    {
        $key = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', ...($private === null ? [] : ['d' => $private])]]);
        \assert($key !== false);
        $this->key = $key;
        $ec = openssl_pkey_get_details($key)['ec'];
        $this->publicKey = "\4" . str_pad($ec['x'], 32, "\0", \STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", \STR_PAD_LEFT);
        $this->auth = $auth ?? random_bytes(16);
    }

    /**
     * @return array<string, string> the body of a request to subscribe
     */
    public function body(string $restaurantKey, string $language = 'de'): array
    {
        return ['endpoint' => $this->endpoint, 'p256dh' => self::base64url($this->publicKey), 'auth' => self::base64url($this->auth), 'language' => $language, 'publicKey' => $restaurantKey];
    }

    public function device(string $restaurantKey, string $language = 'de'): PushDevice
    {
        return PushDevice::fromFields(new RequestFields($this->body($restaurantKey, $language), PushDevice::FIELDS));
    }

    public function read(string $body): string
    {
        $salt = substr($body, 0, 16);
        $length = \ord($body[20]);
        $sender = substr($body, 21, $length);
        $secret = openssl_pkey_derive(self::pem($sender), $this->key, 32);
        \assert(\is_string($secret));
        $input = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $this->publicKey . $sender, $this->auth);
        $record = substr($body, 21 + $length);
        $plain = openssl_decrypt(
            substr($record, 0, -16),
            'aes-128-gcm',
            hash_hkdf('sha256', $input, 16, "Content-Encoding: aes128gcm\0", $salt),
            \OPENSSL_RAW_DATA,
            hash_hkdf('sha256', $input, 12, "Content-Encoding: nonce\0", $salt),
            substr($record, -16),
        );
        \assert(\is_string($plain));
        $plain = rtrim($plain, "\0");
        \assert(str_ends_with($plain, "\2"));

        return substr($plain, 0, -1);
    }

    public static function pem(string $point): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . base64_encode((string) hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point) . "\n-----END PUBLIC KEY-----\n";
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function bytes(string $base64url): string
    {
        return (string) base64_decode(strtr($base64url, '-_', '+/'), true);
    }
}
