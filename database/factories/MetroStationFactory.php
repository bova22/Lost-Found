<?php

namespace Database\Factories;

use App\Models\District;
use App\Models\MetroStation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MetroStation> */
class MetroStationFactory extends Factory
{
    protected $model = MetroStation::class;

    public function definition(): array
    {
        return [
            'name' => 'Станция '.fake()->unique()->word(),
            'slug' => fake()->unique()->slug(2),
            'line' => 'moskovskaya',
            'district_id' => District::factory(),
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
