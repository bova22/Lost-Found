<?php

namespace App\Http\Requests\Items;

use App\Models\Item;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateItemRequest extends ItemMutationRequest
{
    public function authorize(): bool
    {
        $item = $this->route('item');

        return $item instanceof Item && $this->user() !== null && Gate::allows('update', $item);
    }

    public function rules(): array
    {
        $item = $this->route('item');

        return $this->itemRules(false) + [
            'remove_photo_ids' => ['sometimes', 'array', 'max:5'],
            'remove_photo_ids.*' => [
                'required', 'integer', 'min:1', 'distinct',
                Rule::exists('item_photos', 'id')->where('item_id', $item instanceof Item ? $item->getKey() : 0),
            ],
        ];
    }
}
