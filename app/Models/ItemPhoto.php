<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemPhoto extends Model
{
    use HasFactory;

    protected $attributes = [
        'disk' => 'item_photos',
        'mime_type' => 'image/webp',
        'sort_order' => 0,
        'is_cover' => false,
    ];

    protected $fillable = ['disk', 'path', 'mime_type', 'size_bytes', 'width', 'height', 'sort_order'];

    protected $hidden = ['disk', 'path'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'sort_order' => 'integer',
            'is_cover' => 'boolean',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }
}
