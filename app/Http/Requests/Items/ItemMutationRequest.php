<?php

namespace App\Http\Requests\Items;

use App\Enums\ContactMethod;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\Item;
use App\Services\PhotoService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class ItemMutationRequest extends FormRequest
{
    protected function itemRules(bool $creating): array
    {
        $presence = $creating ? 'required' : 'sometimes';

        return [
            'type' => [$presence, Rule::enum(ItemType::class)],
            'status' => ['sometimes', Rule::in([ItemStatus::Draft->value, ItemStatus::Published->value])],
            'category_id' => [$presence, 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'district_id' => ['sometimes', 'nullable', 'integer', Rule::exists('districts', 'id')->where('is_active', true)],
            'metro_station_id' => ['sometimes', 'nullable', 'integer', Rule::exists('metro_stations', 'id')->where('is_active', true)],
            'title' => [$presence, 'string', 'max:150'],
            'description' => [$presence, 'string', 'max:5000'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:100'],
            'color' => ['sometimes', 'nullable', 'string', 'max:100'],
            'distinctive_features' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'location_text' => [$presence, 'string', 'max:255'],
            'event_date' => [$presence, 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::now('Europe/Minsk')->format('Y-m-d')],
            'event_time_from' => ['sometimes', 'nullable', 'date_format:H:i,H:i:s'],
            'event_time_to' => ['sometimes', 'nullable', 'date_format:H:i,H:i:s'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'contact_method' => [$presence, Rule::enum(ContactMethod::class)],
            'photos' => ['sometimes', 'array', 'max:'.PhotoService::MAX_PHOTOS],
            'photos.*' => [
                'required', 'file', 'mimes:jpeg,jpg,png,webp', 'extensions:jpeg,jpg,png,webp',
                'max:'.PhotoService::MAX_UPLOAD_KB,
                Rule::dimensions()->maxWidth(PhotoService::MAX_DIMENSION)->maxHeight(PhotoService::MAX_DIMENSION),
            ],
        ] + $this->protectedRules();
    }

    protected function protectedRules(): array
    {
        return array_fill_keys([
            'id', 'user_id', 'role', 'is_admin', 'published_at', 'closed_at', 'resolution',
            'deleted_at', 'created_at', 'updated_at', 'disk', 'path', 'is_cover', 'sort_order',
        ], ['missing']);
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $item = $this->route('item');
            $item = $item instanceof Item ? $item : null;
            $effective = function (string $field) use ($item): mixed {
                return array_key_exists($field, $this->all()) ? $this->input($field) : $item?->{$field};
            };

            if (empty($effective('district_id')) && empty($effective('metro_station_id'))) {
                $validator->errors()->add('district_id', 'Укажите район или станцию метро.');
            }

            $from = $effective('event_time_from');
            $to = $effective('event_time_to');

            if ($from && $to && ! $validator->errors()->has('event_time_from') && ! $validator->errors()->has('event_time_to')) {
                $from = strlen($from) === 5 ? $from.':00' : $from;
                $to = strlen($to) === 5 ? $to.':00' : $to;

                if ($to < $from) {
                    $validator->errors()->add('event_time_to', 'Конец интервала не может быть раньше начала.');
                }
            }

            $method = $effective('contact_method');
            $method = $method instanceof ContactMethod ? $method : (is_string($method) ? ContactMethod::tryFrom($method) : null);
            $owner = $item ? $item->user()->first() : $this->user();
            $value = match ($method) {
                ContactMethod::Email => $owner?->email,
                ContactMethod::Phone => $owner?->phone,
                ContactMethod::Telegram => $owner?->telegram,
                default => null,
            };

            if ($method && (! is_string($value) || trim($value) === '')) {
                $validator->errors()->add('contact_method', 'Сначала заполните выбранный контакт в своём профиле.');
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (['title', 'brand', 'color', 'location_text'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed[$field] = trim($this->input($field));
            }
        }

        $this->merge($trimmed);
    }

    public function messages(): array
    {
        return [
            'required' => 'Заполните обязательное поле :attribute.',
            'string' => 'Поле :attribute должно быть строкой.',
            'integer' => 'Укажите целое число.',
            'numeric' => 'Укажите число.',
            'array' => 'Укажите список значений.',
            'max' => 'Превышен допустимый размер или длина поля :attribute.',
            'min' => 'Укажите допустимое значение поля :attribute.',
            'between' => 'Значение находится вне допустимого диапазона.',
            'enum' => 'Выберите допустимое значение поля :attribute.',
            'in' => 'Выберите допустимое значение поля :attribute.',
            'exists' => 'Выберите действующее значение справочника.',
            'missing' => 'Это поле изменяется только сервером.',
            'prohibited' => 'Это поле недоступно для данного действия.',
            'date_format' => 'Укажите корректную дату или время.',
            'event_date.before_or_equal' => 'Дата события не может быть в будущем по времени Минска.',
            'file' => 'Выберите корректный файл фотографии.',
            'mimes' => 'Допустимы только изображения JPEG, PNG и WebP.',
            'extensions' => 'Допустимы только расширения jpeg, jpg, png и webp.',
            'dimensions' => 'Размер фотографии не должен превышать 6000 × 6000 пикселей.',
            'photos.max' => 'Можно загрузить не более 5 фотографий.',
            'photos.*.max' => 'Размер фотографии не должен превышать 5 МБ.',
            'distinct' => 'Идентификаторы фотографий не должны повторяться.',
        ];
    }

    public function attributes(): array
    {
        return [
            'title' => 'заголовок', 'description' => 'описание', 'brand' => 'бренд',
            'color' => 'цвет', 'distinctive_features' => 'отличительные признаки',
            'location_text' => 'место события', 'event_date' => 'дата события',
            'type' => 'тип объявления', 'status' => 'статус', 'contact_method' => 'способ связи',
        ];
    }
}
