<?php

namespace App\Http\Requests\Items;

use App\Enums\ItemStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MineItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'nullable', Rule::enum(ItemStatus::class)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    public function messages(): array
    {
        return [
            'enum' => 'Выберите допустимый статус объявления.',
            'integer' => 'Укажите целое число.',
            'min' => 'Номер страницы должен быть положительным.',
            'max' => 'Номер страницы слишком большой.',
        ];
    }
}
