<?php

namespace Database\Factories;

use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Models\Item;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Report> */
class ReportFactory extends Factory
{
    protected $model = Report::class;

    public function definition(): array
    {
        return [
            'item_id' => Item::factory(),
            'reporter_id' => User::factory(),
            'reason' => ReportReason::Spam,
            'comment' => 'Прошу проверить демонстрационное объявление.',
            'status' => ReportStatus::Open,
            'moderator_id' => null,
            'moderator_note' => null,
            'resolved_at' => null,
        ];
    }

    public function resolved(): static
    {
        return $this->state(fn () => [
            'status' => ReportStatus::Resolved,
            'moderator_id' => User::factory()->moderator(),
            'moderator_note' => 'Жалоба проверена.',
            'resolved_at' => now(),
        ]);
    }

    public function dismissed(): static
    {
        return $this->state(fn () => [
            'status' => ReportStatus::Dismissed,
            'moderator_id' => User::factory()->moderator(),
            'moderator_note' => 'Нарушение не подтверждено.',
            'resolved_at' => now(),
        ]);
    }
}
