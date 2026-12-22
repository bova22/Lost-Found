<?php

namespace App\Enums;

enum ResponseStatus: string
{
    case New = 'new';
    case Viewed = 'viewed';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
