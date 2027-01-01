<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use ShopBite\Reservation\RequestFields;
use WebPush\Base64Url;
use WebPush\Exception\OperationException;
use WebPush\Utils;

/**
 * A browser that wants messages: what its PushSubscription has, and the language of its page.
 */
final readonly class PushDevice
{
    /** @var list<string> */
    public const array FIELDS = ['endpoint', 'p256dh', 'auth', 'language', 'publicKey'];

    /** The languages of the storefront. Its service worker writes the text. */
    private const string LANGUAGES = '/^(de|en)$/D';

    private const string ENDPOINT_RULE = 'must be an address at the push service of Chrome, Edge, Firefox or Safari.';

    private function __construct(
        #[\SensitiveParameter]
        public string $endpoint,
        /** 65 bytes, a point of P-256. */
        #[\SensitiveParameter]
        public string $publicKey,
        /** 16 bytes. */
        #[\SensitiveParameter]
        public string $auth,
        public string $language,
        /** The key of the restaurant the browser has subscribed with, base64url. */
        public string $restaurantKey,
    ) {
    }

    public static function fromFields(RequestFields $fields): self
    {
        $publicKey = self::bytes($fields, 'p256dh');
        if (\strlen($publicKey) !== 65 || $publicKey[0] !== "\4" || @openssl_pkey_get_public(Utils::publicKeyToPEM($publicKey)) === false) {
            throw $fields->invalid('p256dh', 'must be the public key of the subscription.');
        }
        $auth = self::bytes($fields, 'auth');
        if (\strlen($auth) !== 16) {
            throw $fields->invalid('auth', 'must be the 16 bytes of the subscription.');
        }

        return new self(
            self::endpoint($fields),
            $publicKey,
            $auth,
            $fields->matching('language', self::LANGUAGES, 'must be "de" or "en".'),
            $fields->matching('publicKey', '/^[A-Za-z0-9_-]{1,100}$/D', 'must be the key from the settings of the shop.'),
        );
    }

    public static function endpoint(RequestFields $fields): string
    {
        $endpoint = $fields->matching('endpoint', '/^\S+$/D', self::ENDPOINT_RULE);

        return PushEndpoint::isKnown($endpoint) ? $endpoint : throw $fields->invalid('endpoint', self::ENDPOINT_RULE);
    }

    private static function bytes(RequestFields $fields, string $field): string
    {
        $rule = 'must be base64url.';

        try {
            return Base64Url::decode($fields->matching($field, '/^[A-Za-z0-9_-]{1,100}={0,2}$/D', $rule));
        } catch (OperationException) {
            throw $fields->invalid($field, $rule);
        }
    }
}
