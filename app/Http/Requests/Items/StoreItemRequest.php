<?php

namespace App\Http\Requests\Items;

use App\Models\Item;
use Illuminate\Support\Facades\Gate;

class StoreItemRequest extends ItemMutationRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('create', Item::class);
    }

    public function rules(): array
    {
        return $this->itemRules(true) + ['remove_photo_ids' => ['missing']];
    }
}
