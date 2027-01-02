<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

/**
 * What a device has heard last of its table.
 */
final readonly class LastHeard
{
    /**
     * @param \DateTimeImmutable $startsAt    the start of the visit it named
     * @param bool               $isConfirmed whether the device has ever heard `confirmed`
     */
    public function __construct(public PushKind $kind, public \DateTimeImmutable $startsAt, public bool $isConfirmed)
    {
    }
}
