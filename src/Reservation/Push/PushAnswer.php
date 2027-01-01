<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

/**
 * What a push service says to a message.
 */
final readonly class PushAnswer
{
    private const int DEFAULT_WAIT_SECONDS = 60;

    /**
     * @param int     $status     0 = no answer
     * @param ?string $retryAfter the header
     */
    public function __construct(public int $status, private ?string $retryAfter = null)
    {
    }

    public function isAccepted(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * The browser has unsubscribed, or is gone.
     */
    public function isGone(): bool
    {
        return \in_array($this->status, [404, 410], true);
    }

    /**
     * After how many seconds the service wants to be asked again, null when it does not.
     */
    public function waitSeconds(\DateTimeImmutable $now): ?int
    {
        if ($this->status !== 429 && ($this->status !== 503 || $this->retryAfter === null)) {
            return null;
        }
        $value = trim((string) $this->retryAfter);
        if (preg_match('/^\d{1,9}$/D', $value) === 1) {
            return max(1, (int) $value);
        }
        $moment = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));

        return $moment === false ? self::DEFAULT_WAIT_SECONDS : max(1, $moment->getTimestamp() - $now->getTimestamp());
    }
}
