<?php

namespace App\Http\Controllers\Api;

use App\Enums\ContactMethod;
use App\Enums\ItemResolution;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Http\Controllers\Controller;
use App\Services\CatalogService;
use App\Services\PhotoService;
use App\Services\ReferenceData;
use App\Support\ApiResponse;
use BackedEnum;
use Illuminate\Http\JsonResponse;

class ReferenceDataController extends Controller
{
    public function index(ReferenceData $references): JsonResponse
    {
        return ApiResponse::success([
            ...$references->lists(),
            'item_types' => $this->options(ItemType::cases(), ['lost' => 'Потеряно', 'found' => 'Найдено']),
            'item_statuses' => $this->options(ItemStatus::cases(), [
                'draft' => 'Черновик', 'published' => 'Опубликовано', 'closed' => 'Закрыто', 'hidden' => 'Скрыто',
            ]),
            'contact_methods' => $this->options(ContactMethod::cases(), [
                'email' => 'Электронная почта', 'phone' => 'Телефон', 'telegram' => 'Telegram',
            ]),
            'resolutions' => $this->options(ItemResolution::cases(), [
                'returned' => 'Вещь возвращена', 'owner_found' => 'Владелец найден',
                'not_found' => 'Не найдено', 'other' => 'Другое',
            ]),
            'limits' => [
                'timezone' => 'Europe/Minsk',
                'per_page' => CatalogService::PER_PAGE,
                'title_max_length' => 150,
                'description_max_length' => 5000,
                'brand_max_length' => 100,
                'color_max_length' => 100,
                'distinctive_features_max_length' => 1000,
                'location_text_max_length' => 255,
                'search_max_length' => 200,
                'photos' => [
                    'min_published' => 1,
                    'max' => PhotoService::MAX_PHOTOS,
                    'max_size_kb' => PhotoService::MAX_UPLOAD_KB,
                    'max_width' => PhotoService::MAX_DIMENSION,
                    'max_height' => PhotoService::MAX_DIMENSION,
                    'max_pixels' => PhotoService::MAX_PIXELS,
                    'thumbnail_max_dimension' => PhotoService::THUMBNAIL_DIMENSION,
                    'extensions' => PhotoService::EXTENSIONS,
                ],
            ],
        ]);
    }

    /** @param list<BackedEnum> $cases */
    private function options(array $cases, array $labels): array
    {
        return array_map(static fn (BackedEnum $case): array => [
            'value' => $case->value,
            'label' => $labels[$case->value],
        ], $cases);
    }
}
