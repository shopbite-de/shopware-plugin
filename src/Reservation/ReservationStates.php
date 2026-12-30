<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * The state machine `shopbite_reservation.state`: names of states and actions, as the migration
 * creates them. When which step is possible: ReservationSteps.
 */
final class ReservationStates
{
    public const string MACHINE = 'shopbite_reservation.state';

    public const string CONFIRMED = 'confirmed';
    public const string SEATED = 'seated';
    public const string NO_SHOW = 'no_show';
    public const string CANCELLED = 'cancelled';

    public const string ACTION_CANCEL = 'cancel';
    public const string ACTION_SEAT = 'seat';
    public const string ACTION_NO_SHOW = 'no_show';
    public const string ACTION_TAKE_BACK = 'take_back';

    public const string ACTION_RESTORE = 'restore';

    /** @var list<string> the states in which a reservation takes its tables, until its end or until it is freed */
    public const array BLOCKING = [self::CONFIRMED, self::SEATED];

    /**
     * An action must not lead to a state in which it is possible itself: Shopware takes it as done
     * there and does nothing. Hence "take back" for the way from seated to confirmed.
     *
     * @var list<array{string, string, string}> action, from, to
     */
    public const array TRANSITIONS = [
        [self::ACTION_CANCEL, self::CONFIRMED, self::CANCELLED],
        [self::ACTION_SEAT, self::CONFIRMED, self::SEATED],
        [self::ACTION_SEAT, self::NO_SHOW, self::SEATED],
        [self::ACTION_NO_SHOW, self::CONFIRMED, self::NO_SHOW],
        [self::ACTION_TAKE_BACK, self::SEATED, self::CONFIRMED],
        [self::ACTION_RESTORE, self::CANCELLED, self::CONFIRMED],
    ];
}
