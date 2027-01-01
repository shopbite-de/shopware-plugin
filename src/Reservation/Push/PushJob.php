<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

/**
 * A claimed message with its device and the reservation as it is now.
 */
final readonly class PushJob
{
    public function __construct(
        public PushKind $kind,
        public \DateTimeImmutable $plannedFor,
        public \DateTimeImmutable $validUntil,
        /** With this one. */
        public int $attempts,
        public string $subscriptionId,
        #[\SensitiveParameter]
        public string $endpoint,
        #[\SensitiveParameter]
        public string $publicKey,
        #[\SensitiveParameter]
        public string $auth,
        public string $language,
        /** Of the restaurant's key the browser has subscribed with. */
        public string $keyFingerprint,
        public string $salesChannelId,
        public string $reservationId,
        public string $state,
        public \DateTimeImmutable $startsAt,
    ) {
    }
}
