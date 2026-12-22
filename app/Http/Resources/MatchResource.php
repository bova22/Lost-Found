<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_item_id' => $this->source_item_id,
            'candidate_item_id' => $this->candidate_item_id,
            'candidate_item' => new ItemResource($this->whenLoaded('candidateItem')),
            'score' => (float) $this->score,
            'level' => $this->level,
            'reasons' => $this->reasons_json ?? [],
            'breakdown' => $this->breakdown ?? [],
            'date_difference' => $this->date_difference,
            'algorithm_version' => $this->algorithm_version,
            'calculated_at' => $this->calculated_at?->toISOString(),
        ];
    }
}
