<?php

namespace App\Enums;

enum ItemStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Closed = 'closed';
    case Hidden = 'hidden';
}
