<?php

namespace App\Models;

use App\Enums\ResponseStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemResponse extends Model
{
    use HasFactory;

    protected $table = 'responses';

    protected $attributes = ['status' => 'new'];

    protected $fillable = ['message'];

    protected $hidden = ['active_marker'];

    protected function casts(): array
    {
        return ['status' => ResponseStatus::class, 'active_marker' => 'integer'];
    }

    /** Both the JSON API and the Blade inbox must use the authenticated participant. */
    public function scopeMailbox(Builder $query, User $user, bool $outgoing = false): Builder
    {
        if ($outgoing) {
            return $query->where('responder_id', $user->getKey());
        }

        return $query->whereHas('item', fn ($items) => $items->withTrashed()->where('user_id', $user->getKey()));
    }

    public static function unreadFor(User $user): int
    {
        return self::where('status', ResponseStatus::New)
            ->whereHas('item', fn ($items) => $items->published()->where('user_id', $user->getKey()))
            ->count();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responder_id');
    }
}
