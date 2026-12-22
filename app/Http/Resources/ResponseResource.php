<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ResponseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'item_id' => $this->item_id,
            'item' => $this->whenLoaded('item', fn () => $this->item && \Illuminate\Support\Facades\Gate::forUser($request->user())->allows('view', $this->item) ? new ItemResource($this->item) : null),
            'responder' => $this->whenLoaded('responder', fn () => ['id' => $this->responder->id, 'name' => $this->responder->name]),
            'message' => $this->message,
            'status' => $this->status,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
