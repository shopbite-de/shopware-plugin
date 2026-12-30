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

    public const string REQUESTED = 'requested';
    public const string DECLINED = 'declined';
    public const string EXPIRED = 'expired';
    public const string CONFIRMED = 'confirmed';
    public const string SEATED = 'seated';
    public const string NO_SHOW = 'no_show';
    public const string CANCELLED = 'cancelled';

    public const string ACTION_CONFIRM = 'confirm';
    public const string ACTION_DECLINE = 'decline';
    public const string ACTION_EXPIRE = 'expire';
    public const string ACTION_CANCEL = 'cancel';
    public const string ACTION_SEAT = 'seat';
    public const string ACTION_NO_SHOW = 'no_show';
    public const string ACTION_TAKE_BACK = 'take_back';

    public const string ACTION_RESTORE = 'restore';

    /**
     * The states in which a reservation takes its tables, until its end or until it is freed. A
     * request only while its hold time runs: after that it is read as expired, whatever is stored.
     *
     * @var list<string>
     */
    public const array BLOCKING = [self::REQUESTED, self::CONFIRMED, self::SEATED];

    /** @var array<string, array{string, string}> state => name in German and English */
    public const array NAMES = [
        self::CONFIRMED => ['Bestätigt', 'Confirmed'],
        self::SEATED => ['Am Tisch', 'Seated'],
        self::NO_SHOW => ['Nicht erschienen', 'Not shown up'],
        self::CANCELLED => ['Storniert', 'Cancelled'],
        self::REQUESTED => ['Angefragt', 'Requested'],
        self::DECLINED => ['Abgelehnt', 'Declined'],
        self::EXPIRED => ['Nicht beantwortet', 'Not answered'],
    ];

    /**
     * Those of requests by guests, see TRANSITIONS.
     *
     * @var list<array{string, string, string}> action, from, to
     */
    public const array REQUEST_TRANSITIONS = [
        [self::ACTION_CONFIRM, self::REQUESTED, self::CONFIRMED],
        [self::ACTION_CONFIRM, self::EXPIRED, self::CONFIRMED],
        [self::ACTION_DECLINE, self::REQUESTED, self::DECLINED],
        [self::ACTION_DECLINE, self::EXPIRED, self::DECLINED],
        [self::ACTION_EXPIRE, self::REQUESTED, self::EXPIRED],
        [self::ACTION_CANCEL, self::REQUESTED, self::CANCELLED],
        [self::ACTION_CANCEL, self::EXPIRED, self::CANCELLED],
    ];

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
        ...self::REQUEST_TRANSITIONS,
    ];
}
