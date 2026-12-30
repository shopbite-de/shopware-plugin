<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Guest;

/**
 * What a guest who wishes for a moment is told about it, by its name in the answer. All but the last
 * one come from GuestTimes; whether a table is free then is up to GuestTables.
 */
enum GuestTime: string
{
    case Offered = 'free';
    case TooSoon = 'tooSoon';
    case TooFar = 'tooFar';
    case Holiday = 'holiday';
    case Closed = 'closed';
    case Between = 'between';
    case Taken = 'taken';
}
