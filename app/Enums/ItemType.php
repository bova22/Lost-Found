<?php

namespace App\Enums;

enum ItemType: string
{
    case Lost = 'lost';
    case Found = 'found';

    public function opposite(): self
    {
        return $this === self::Lost ? self::Found : self::Lost;
    }
}
