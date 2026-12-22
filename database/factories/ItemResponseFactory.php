<?php

namespace Database\Factories;

use App\Enums\ResponseStatus;
use App\Models\Item;
use App\Models\ItemResponse;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ItemResponse> */
class ItemResponseFactory extends Factory
{
    protected $model = ItemResponse::class;

    public function definition(): array
    {
        return [
            'item_id' => Item::factory(),
            'responder_id' => User::factory(),
            'message' => 'Могу помочь с поиском; дополнительные признаки сообщу лично.',
            'status' => ResponseStatus::New,
        ];
    }

    public function viewed(): static
    {
        return $this->state(fn () => ['status' => ResponseStatus::Viewed]);
    }

    public function accepted(): static
    {
        return $this->state(fn () => ['status' => ResponseStatus::Accepted]);
    }

    public function rejected(): static
    {
        return $this->state(fn () => ['status' => ResponseStatus::Rejected]);
    }
}
