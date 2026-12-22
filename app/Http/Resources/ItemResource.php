<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Explicit allow-list: contact values, filesystem paths and coordinates stay private. */
class ItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $own = $user && $user->id === $this->user_id;
        $status = $this->status instanceof \BackedEnum ? $this->status->value : $this->status;
        $editable = in_array($status, ['draft', 'published'], true);

        return [
            'id' => $this->id,
            'type' => $this->type,
            'status' => $this->status,
            'title' => $this->title,
            'description' => $this->description,
            'brand' => $this->brand,
            'color' => $this->color,
            'distinctive_features' => $this->distinctive_features,
            'event_date' => $this->event_date?->format('Y-m-d'),
            'event_time_from' => $this->event_time_from,
            'event_time_to' => $this->event_time_to,
            'location_text' => $this->location_text,
            'contact_method' => $this->contact_method,
            'resolution' => $this->resolution,
            'published_at' => $this->published_at?->toISOString(),
            'closed_at' => $this->closed_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'author' => $this->whenLoaded('user', fn () => ['id' => $this->user->id, 'name' => $this->user->name]),
            'category' => $this->whenLoaded('category', fn () => $this->reference($this->category)),
            'district' => $this->whenLoaded('district', fn () => $this->reference($this->district)),
            'metro_station' => $this->whenLoaded('metroStation', fn () => $this->reference($this->metroStation, true)),
            'photos' => $this->whenLoaded('photos', fn () => $this->photos->values()->map(fn ($photo, $index) => [
                'id' => $photo->id,
                'url' => url('/api/photos/'.$photo->id),
                'width' => $photo->width,
                'height' => $photo->height,
                'sort_order' => $photo->sort_order,
                'is_cover' => (bool) $photo->is_cover || $index === 0,
            ])),
            'permissions' => [
                'is_owner' => (bool) $own,
                'can_edit' => (bool) ($user && ($own || $user->isAdmin()) && $editable),
                'can_delete' => (bool) ($user && ($own || $user->isAdmin())),
                'can_close' => (bool) ($own && $editable),
                'can_view_matches' => (bool) $own,
                'can_respond' => (bool) ($user && ! $own && $status === 'published'),
                'can_reveal_contact' => (bool) ($user && ! $own && $status === 'published'),
            ],
        ];
    }

    private function reference($reference, bool $metro = false): ?array
    {
        if (! $reference) {
            return null;
        }
        $data = ['id' => $reference->id, 'name' => $reference->name, 'slug' => $reference->slug];
        if ($metro) {
            $data['line'] = $reference->line;
        }

        return $data;
    }
}
