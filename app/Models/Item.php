<?php

namespace App\Models;

use App\Enums\ContactMethod;
use App\Enums\ItemResolution;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Item extends Model
{
    use HasFactory, SoftDeletes;

    // Ownership, publication status and audit fields are assigned only by services.
    protected $fillable = [
        'category_id', 'district_id', 'metro_station_id', 'type', 'title',
        'description', 'brand', 'color', 'distinctive_features', 'location_text',
        'event_date', 'event_time_from', 'event_time_to', 'latitude', 'longitude', 'contact_method',
    ];

    protected function casts(): array
    {
        return [
            'type' => ItemType::class,
            'status' => ItemStatus::class,
            'contact_method' => ContactMethod::class,
            'resolution' => ItemResolution::class,
            'event_date' => 'immutable_date',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'published_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    protected function eventDate(): Attribute
    {
        // Eloquent otherwise writes midnight timestamps for date casts on SQLite.
        return Attribute::make(set: fn (mixed $value): ?string => $value === null ? null : (
            $value instanceof DateTimeInterface
                ? $value->format('Y-m-d')
                : CarbonImmutable::parse($value, 'Europe/Minsk')->format('Y-m-d')
        ));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function metroStation(): BelongsTo
    {
        return $this->belongsTo(MetroStation::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ItemPhoto::class)->orderBy('sort_order')->orderBy('id');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(ItemMatch::class, 'source_item_id');
    }

    public function candidateMatches(): HasMany
    {
        return $this->hasMany(ItemMatch::class, 'candidate_item_id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(ItemResponse::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function moderationLogs(): HasMany
    {
        return $this->hasMany(ModerationLog::class);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('status'), ItemStatus::Published->value)
            ->whereNull($this->qualifyColumn('deleted_at'));
    }

    public function scopeActive(Builder $query): Builder
    {
        return $this->scopePublished($query);
    }
}
