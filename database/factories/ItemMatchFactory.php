<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\ItemMatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ItemMatch> */
class ItemMatchFactory extends Factory
{
    protected $model = ItemMatch::class;

    public function definition(): array
    {
        return [
            'source_item_id' => Item::factory()->lost(),
            'candidate_item_id' => function (array $attributes) {
                $source = Item::findOrFail($attributes['source_item_id']);

                return Item::factory()->found()->create([
                    'category_id' => $source->category_id,
                    'district_id' => $source->district_id,
                    'metro_station_id' => $source->metro_station_id,
                    'event_date' => $source->event_date,
                ])->id;
            },
            'score' => 62,
            'level' => 'medium',
            'reasons_json' => [
                ['feature' => 'category', 'label' => 'Одна категория', 'points' => 30, 'detail' => ['basis' => 'fixture']],
                ['feature' => 'date', 'label' => 'Близкие даты', 'points' => 20, 'detail' => ['difference_days' => 0]],
                ['feature' => 'place', 'label' => 'Один район', 'points' => 12, 'detail' => ['basis' => 'district']],
            ],
            'breakdown' => ['category' => 30, 'date' => 20, 'place' => 12, 'keywords' => 0, 'color' => 0, 'brand' => 0, 'features' => 0],
            'date_difference' => 0,
            'algorithm_version' => '1.0.0',
            'matching_fingerprint' => null,
            'calculated_at' => now(),
            'dismissed_at' => null,
        ];
    }

    public function dismissed(): static
    {
        return $this->state(fn () => ['dismissed_at' => now()]);
    }
}
