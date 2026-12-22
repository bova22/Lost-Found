<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemMatch extends Model
{
    use HasFactory;

    protected $table = 'matches';

    // All matching evidence is derived server-side, never accepted from request input.
    protected $guarded = ['*'];

    protected $hidden = ['matching_fingerprint'];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:2',
            'reasons_json' => 'array',
            'breakdown' => 'array',
            'date_difference' => 'integer',
            'calculated_at' => 'immutable_datetime',
            'dismissed_at' => 'immutable_datetime',
        ];
    }

    public function sourceItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'source_item_id');
    }

    public function candidateItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'candidate_item_id');
    }
}
