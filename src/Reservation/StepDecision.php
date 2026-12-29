<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

enum StepDecision
{
    /** The step takes place. */
    case Apply;

    /** It has already happened: nothing is written, the answer is the present reservation. */
    case Same;

    /** Changed since the staff saw it. */
    case Changed;

    /** Not in this state. */
    case NotPossible;

    /** No guest can be missing before the visit begins. */
    case NotStarted;

    /** The planned end has passed. */
    case Over;
}
