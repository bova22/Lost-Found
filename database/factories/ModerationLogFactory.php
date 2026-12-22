<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\ModerationLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ModerationLog> */
class ModerationLogFactory extends Factory
{
    protected $model = ModerationLog::class;

    public function definition(): array
    {
        return [
            'moderator_id' => User::factory()->moderator(),
            'item_id' => Item::factory()->hidden(),
            'report_id' => null,
            'action' => 'item_hidden',
            'details_json' => ['from' => 'published', 'to' => 'hidden', 'note' => 'Тестовая модерация.'],
            'created_at' => now(),
        ];
    }
}
