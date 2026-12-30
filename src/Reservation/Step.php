<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

/**
 * What the staff does with a reservation, by its name in the route.
 */
enum Step: string
{
    case Confirm = 'confirm';
    case Decline = 'decline';
    case Cancel = 'cancel';
    case Seat = 'seat';
    case NoShow = 'no-show';
    case Free = 'free';
    case Move = 'move';
    case Change = 'change';
    case Restore = 'restore';
    case Resume = 'resume';

    /**
     * The action of Shopware's state machine from this state; null when the state stays.
     */
    public function transition(string $state): ?string
    {
        return match ($this) {
            self::Confirm => ReservationStates::ACTION_CONFIRM,
            self::Decline => ReservationStates::ACTION_DECLINE,
            self::Cancel => ReservationStates::ACTION_CANCEL,
            self::Seat => ReservationStates::ACTION_SEAT,
            self::NoShow => $state === ReservationStates::SEATED ? ReservationStates::ACTION_TAKE_BACK : ReservationStates::ACTION_NO_SHOW,
            self::Restore => ReservationStates::ACTION_RESTORE,
            self::Free, self::Move, self::Change, self::Resume => null,
        };
    }
}
