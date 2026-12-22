<?php

namespace App\Http\Controllers\Api;

use App\Enums\ItemStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ItemResource;
use App\Models\Favorite;
use App\Models\Item;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FavoriteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $items = Item::published()->whereHas('favorites', fn ($favorites) => $favorites->where('user_id', $request->user()->id))
            ->with(['user', 'category', 'district', 'metroStation', 'photos'])->orderByDesc('published_at')->orderByDesc('id')->paginate(12)->withQueryString();

        return ApiResponse::paginated($items, ItemResource::class);
    }

    public function store(Request $request, Item $item): JsonResponse
    {
        DB::transaction(function () use ($request, $item) {
            $item = Item::query()->lockForUpdate()->findOrFail($item->id);
            abort_unless($item->status === ItemStatus::Published, 404);
            if (! Favorite::query()->where('item_id', $item->id)->where('user_id', $request->user()->id)->exists()) {
                $favorite = new Favorite;
                $favorite->forceFill(['item_id' => $item->id, 'user_id' => $request->user()->id])->save();
            }
        }, 3);

        return ApiResponse::success(['item_id' => $item->id, 'is_favorite' => true]);
    }

    public function destroy(Request $request, Item $item): JsonResponse
    {
        Favorite::query()->where('item_id', $item->id)->where('user_id', $request->user()->id)->delete();

        return ApiResponse::success(null, 204);
    }
}
