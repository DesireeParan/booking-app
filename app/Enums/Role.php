<?php

namespace App\Enums;

enum Role: string
{
    case Member = 'member';
    case Librarian = 'librarian';
    case Admin = 'admin';
}
