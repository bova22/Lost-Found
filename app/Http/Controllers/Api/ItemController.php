<?php

namespace App\Http\Controllers\Api;

use App\Enums\ContactMethod;
use App\Enums\ItemStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Items\CatalogRequest;
use App\Http\Requests\Items\CloseItemRequest;
use App\Http\Requests\Items\MineItemsRequest;
use App\Http\Requests\Items\StoreItemRequest;
use App\Http\Requests\Items\UpdateItemRequest;
use App\Http\Resources\ItemResource;
use App\Models\Item;
use App\Services\CatalogService;
use App\Services\ItemService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class ItemController extends Controller
{
    public function __construct(
        private readonly ItemService $items,
        private readonly CatalogService $catalog,
    ) {}

    public function index(CatalogRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Item::class);

        return ApiResponse::paginated($this->catalog->paginate($request->validated()), ItemResource::class);
    }

    public function show(Item $item): JsonResponse
    {
        if ($item->trashed() || Gate::denies('view', $item)) {
            // Do not disclose the existence of drafts/hidden/closed items to others.
            abort(404);
        }

        $item->load(CatalogService::RELATIONS);

        return ApiResponse::success(ItemResource::make($item));
    }

    public function store(StoreItemRequest $request): JsonResponse
    {
        Gate::authorize('create', Item::class);
        $item = $this->items->create(
            $request->user(),
            Arr::except($request->validated(), ['photos']),
            $request->file('photos', []),
        );

        return ApiResponse::success(ItemResource::make($item), 201);
    }

    public function update(UpdateItemRequest $request, Item $item): JsonResponse
    {
        Gate::authorize('update', $item);
        $data = $request->validated();
        $item = $this->items->update(
            $item,
            Arr::except($data, ['photos', 'remove_photo_ids']),
            $request->file('photos', []),
            $data['remove_photo_ids'] ?? [],
        );

        return ApiResponse::success(ItemResource::make($item));
    }

    public function destroy(Item $item): JsonResponse
    {
        Gate::authorize('delete', $item);
        $this->items->delete($item);

        return ApiResponse::success(null, 204);
    }

    public function close(CloseItemRequest $request, Item $item): JsonResponse
    {
        Gate::authorize('close', $item);
        $item = $this->items->close($item, $request->validated());

        return ApiResponse::success(ItemResource::make($item));
    }

    public function mine(MineItemsRequest $request): JsonResponse
    {
        return ApiResponse::paginated($this->catalog->mine($request->user(), $request->validated()), ItemResource::class);
    }

    public function contact(Request $request, Item $item): JsonResponse
    {
        if ($item->trashed() || $item->status !== ItemStatus::Published) {
            abort(404);
        }

        Gate::authorize('revealContact', $item);
        $owner = $item->user()->firstOrFail();
        $method = $item->contact_method;
        $value = match ($method) {
            ContactMethod::Email => $owner->email,
            ContactMethod::Phone => $owner->phone,
            ContactMethod::Telegram => $owner->telegram,
        };

        if (! is_string($value) || trim($value) === '') {
            return ApiResponse::error('Контакт временно недоступен.', 409);
        }

        // Only an explicit authenticated endpoint reveals the selected full value.
        // Never return the entire owner model or unrelated contact channels.
        return ApiResponse::success(['contact_method' => $method->value, 'value' => $value]);
    }
}
