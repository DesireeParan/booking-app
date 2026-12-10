<?php

namespace App\Enums;

enum ReservationStatus: string
{
    case Waiting = 'waiting';
    case Ready = 'ready';
    case Fulfilled = 'fulfilled';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}
