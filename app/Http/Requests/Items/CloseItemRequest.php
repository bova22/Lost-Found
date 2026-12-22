<?php

namespace App\Http\Requests\Items;

use App\Enums\ItemResolution;
use App\Models\Item;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CloseItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        $item = $this->route('item');

        return $item instanceof Item && $this->user() !== null && Gate::allows('close', $item);
    }

    public function rules(): array
    {
        return ['resolution' => ['required', Rule::enum(ItemResolution::class)]]
            + array_fill_keys([
                'id', 'user_id', 'role', 'status', 'published_at', 'closed_at',
                'deleted_at', 'created_at', 'updated_at', 'photos', 'remove_photo_ids',
            ], ['missing']);
    }

    public function messages(): array
    {
        return [
            'resolution.required' => 'Укажите результат поиска.',
            'resolution.enum' => 'Выберите допустимый результат поиска.',
            'missing' => 'Это поле изменяется только сервером.',
        ];
    }
}
