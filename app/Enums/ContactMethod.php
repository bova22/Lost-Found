<?php

namespace App\Enums;

enum ContactMethod: string
{
    case Email = 'email';
    case Phone = 'phone';
    case Telegram = 'telegram';
}
