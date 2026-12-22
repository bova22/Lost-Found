<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\ItemPhoto;
use Database\Factories\Support\WebpFixture;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ItemPhoto> */
class ItemPhotoFactory extends Factory
{
    protected $model = ItemPhoto::class;

    public function definition(): array
    {
        return [
            'item_id' => Item::factory(),
            'disk' => 'item_photos',
            'path' => (string) Str::uuid().'.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 1,
            'width' => 320,
            'height' => 240,
            'sort_order' => 0,
            'is_cover' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (ItemPhoto $photo): void {
            $metadata = WebpFixture::write($photo->disk, $photo->path, (int) $photo->id, $photo->width, $photo->height);
            $photo->forceFill($metadata)->save();
            $firstId = $photo->item->photos()->value('id');
            $photo->item->photos()->update(['is_cover' => false]);
            $photo->item->photos()->whereKey($firstId)->update(['is_cover' => true]);
            $photo->refresh();
        });
    }
}
