<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

/**
 * The key pair a restaurant signs its messages with (VAPID, RFC 8292), both halves as base64url.
 */
final readonly class PushKey
{
    public function __construct(public string $public, #[\SensitiveParameter] public string $private)
    {
    }

    /**
     * Eight bytes that tell this key from another one.
     */
    public function fingerprint(): string
    {
        return substr(hash('sha256', $this->public, true), 0, 8);
    }

    /**
     * Without the private half, for whatever prints objects.
     *
     * @return array<string, string>
     *
     * @psalm-suppress PossiblyUnusedMethod Called by PHP
     */
    public function __debugInfo(): array
    {
        return ['public' => $this->public];
    }
}
