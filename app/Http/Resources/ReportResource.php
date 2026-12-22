<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'item_id' => $this->item_id,
            'item' => $this->whenLoaded('item', fn () => $this->item && \Illuminate\Support\Facades\Gate::forUser($request->user())->allows('view', $this->item) ? new ItemResource($this->item) : null),
            'reporter' => $this->whenLoaded('reporter', fn () => ['id' => $this->reporter->id, 'name' => $this->reporter->name]),
            'reason' => $this->reason,
            'comment' => $this->comment,
            'status' => $this->status,
            'moderator_id' => $this->moderator_id,
            'moderator_note' => $this->moderator_note,
            'resolved_at' => $this->resolved_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
