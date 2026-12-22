<?php

namespace Database\Factories;

use App\Enums\ContactMethod;
use App\Enums\ItemResolution;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\Category;
use App\Models\District;
use App\Models\Item;
use App\Models\MetroStation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Item> */
class ItemFactory extends Factory
{
    protected $model = Item::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'category_id' => Category::factory(),
            'district_id' => District::factory(),
            'metro_station_id' => null,
            'type' => fake()->randomElement(ItemType::cases()),
            'status' => ItemStatus::Published,
            'title' => fake()->sentence(5),
            'description' => fake()->paragraphs(2, true),
            'brand' => null,
            'color' => fake()->randomElement(['чёрный', 'белый', 'красный', 'синий']),
            'distinctive_features' => null,
            'location_text' => 'Минск, '.fake()->streetName(),
            'event_date' => CarbonImmutable::today('Europe/Minsk')->subDays(fake()->numberBetween(0, 30))->format('Y-m-d'),
            'event_time_from' => null,
            'event_time_to' => null,
            'latitude' => null,
            'longitude' => null,
            'contact_method' => ContactMethod::Email,
            'published_at' => now(),
            'resolution' => null,
            'closed_at' => null,
        ];
    }

    public function lost(): static
    {
        return $this->state(fn () => ['type' => ItemType::Lost]);
    }

    public function found(): static
    {
        return $this->state(fn () => ['type' => ItemType::Found]);
    }

    public function published(): static
    {
        return $this->state(fn () => ['status' => ItemStatus::Published, 'published_at' => now(), 'resolution' => null, 'closed_at' => null]);
    }

    public function draft(): static
    {
        return $this->state(fn () => ['status' => ItemStatus::Draft, 'published_at' => null, 'resolution' => null, 'closed_at' => null]);
    }

    public function hidden(): static
    {
        return $this->state(fn () => ['status' => ItemStatus::Hidden, 'published_at' => now()]);
    }

    public function closed(): static
    {
        return $this->state(fn () => ['status' => ItemStatus::Closed, 'resolution' => ItemResolution::Returned, 'closed_at' => now(), 'published_at' => now()]);
    }

    public function atMetro(): static
    {
        return $this->state(fn () => ['district_id' => null, 'metro_station_id' => MetroStation::factory()]);
    }

    public function withPhotos(int $count = 1): static
    {
        return $this->has(ItemPhotoFactory::new()->count($count), 'photos');
    }
}
