<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedbackMessage extends Model
{
    public const TOPICS = [
        'question' => 'Вопрос о сервисе',
        'problem' => 'Ошибка на сайте',
        'idea' => 'Предложение',
    ];

    protected $fillable = ['name', 'email', 'topic', 'message'];

    protected $hidden = ['email', 'message', 'name'];
}
