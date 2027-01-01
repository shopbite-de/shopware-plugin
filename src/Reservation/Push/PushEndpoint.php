<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

/**
 * The address of a device at the push service of its browser. It comes from the browser, so the shop
 * would send a request wherever somebody wants: only known push services, over https on its port.
 *
 * Read with one pattern and not with parse_url(), which reads some addresses in another way than curl.
 */
final readonly class PushEndpoint
{
    public const int MAX_LENGTH = 2048;

    /**
     * The services of the browsers, by what their makers document:
     * Chrome, Edge on Android, Opera, Samsung (Firebase); Firefox (Mozilla autopush); Safari (Apple:
     * `*.push.apple.com`); Edge on Windows (Windows Notification Service: `*.notify.windows.com`).
     *
     * A name that begins with a dot stands for everything below it.
     *
     * @var list<string>
     */
    private const array SERVICES = [
        'fcm.googleapis.com',
        'updates.push.services.mozilla.com',
        '.push.apple.com',
        '.notify.windows.com',
    ];

    private const string PATTERN = '#^https://([a-z0-9-]+(?:\.[a-z0-9-]+)+)(?::443)?/[A-Za-z0-9._~:/?@!$&\'()*+,;=%\[\]-]+$#D';

    public static function isKnown(#[\SensitiveParameter] string $endpoint): bool
    {
        return \strlen($endpoint) <= self::MAX_LENGTH
            && preg_match(self::PATTERN, $endpoint, $parts) === 1
            && array_any(self::SERVICES, static fn (string $service): bool => $service[0] === '.' ? str_ends_with($parts[1], $service) : $parts[1] === $service);
    }

    /**
     * For a log: which service it is, never whose device.
     */
    public static function service(#[\SensitiveParameter] string $endpoint): string
    {
        return preg_match(self::PATTERN, $endpoint, $parts) === 1 ? $parts[1] : 'unknown';
    }
}
