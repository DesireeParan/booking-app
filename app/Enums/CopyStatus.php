<?php

namespace App\Enums;

enum CopyStatus: string
{
    case Available = 'available';
    case OnLoan = 'on_loan';
    case OnHold = 'on_hold';
    case Lost = 'lost';
    case Damaged = 'damaged';
}
