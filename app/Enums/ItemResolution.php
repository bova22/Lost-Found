<?php

namespace App\Enums;

enum ItemResolution: string
{
    case Returned = 'returned';
    case OwnerFound = 'owner_found';
    case NotFound = 'not_found';
    case Other = 'other';
}
