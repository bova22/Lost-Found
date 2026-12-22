<?php

namespace App\Enums;

enum ReportReason: string
{
    case Spam = 'spam';
    case Fraud = 'fraud';
    case Inappropriate = 'inappropriate';
    case PersonalData = 'personal_data';
    case Other = 'other';
}
