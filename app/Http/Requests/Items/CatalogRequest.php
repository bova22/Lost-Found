<?php

namespace App\Http\Requests\Items;

use App\Enums\ItemType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CatalogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'type' => ['sometimes', Rule::in(['all', ItemType::Lost->value, ItemType::Found->value])],
            'category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')],
            'district_id' => ['sometimes', 'nullable', 'integer', Rule::exists('districts', 'id')],
            'metro_station_id' => ['sometimes', 'nullable', 'integer', Rule::exists('metro_stations', 'id')],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'has_photo' => ['sometimes', 'nullable', 'boolean'],
            'sort' => ['sometimes', Rule::in(['newest', 'oldest', 'relevance'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->filled('date_from') && $this->filled('date_to')
                && ! $validator->errors()->has('date_from') && ! $validator->errors()->has('date_to')
                && $this->input('date_from') > $this->input('date_to')) {
                $validator->errors()->add('date_to', 'Конец диапазона дат не может быть раньше начала.');
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('q'))) {
            $this->merge(['q' => trim($this->input('q'))]);
        }
    }

    public function messages(): array
    {
        return [
            'string' => 'Укажите текст поискового запроса.',
            'q.max' => 'Поисковый запрос не должен превышать 200 символов.',
            'in' => 'Выберите допустимое значение фильтра.',
            'integer' => 'Укажите целое число.',
            'exists' => 'Выберите значение справочника.',
            'date_format' => 'Укажите дату в формате ГГГГ-ММ-ДД.',
            'boolean' => 'Укажите 0 или 1.',
            'page.min' => 'Номер страницы должен быть положительным.',
            'page.max' => 'Номер страницы слишком большой.',
        ];
    }
}
