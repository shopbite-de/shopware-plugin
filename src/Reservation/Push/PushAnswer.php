<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

/**
 * What a push service says to a message.
 */
final readonly class PushAnswer
{
    private const int DEFAULT_WAIT_SECONDS = 60;

    /** Without a connection: after the first, second, ... attempt. */
    private const array WAITS = [60, 300, 900, 3600];

    /**
     * @param int     $status     0 = no answer
     * @param ?string $retryAfter the header
     * @param bool    $isSent     false = there was no connection, so nobody can have got the message
     */
    public function __construct(public int $status, private ?string $retryAfter = null, private bool $isSent = true)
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
     * It does not take what this shop sends: the request, the signature or the length. The next message
     * to this device would fare the same.
     */
    public function isRefused(): bool
    {
        return \in_array($this->status, [400, 401, 403, 413], true);
    }

    /**
     * After how many seconds it is worth another attempt, null when it is not.
     *
     * @param int $attempts how many there were
     */
    public function waitSeconds(\DateTimeImmutable $now, int $attempts): ?int
    {
        if ($attempts >= PushPlan::MAX_ATTEMPTS) {
            return null;
        }
        if (!$this->isSent) {
            return self::WAITS[$attempts - 1] ?? null;
        }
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
