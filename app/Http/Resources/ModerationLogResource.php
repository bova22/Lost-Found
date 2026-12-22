<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ModerationLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'moderator_id' => $this->moderator_id,
            'moderator' => $this->whenLoaded('moderator', fn () => ['id' => $this->moderator->id, 'name' => $this->moderator->name]),
            'item_id' => $this->item_id,
            'report_id' => $this->report_id,
            'action' => $this->action,
            'details' => $this->details_json,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
