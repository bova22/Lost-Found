<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\MatchResource;
use App\Models\Item;
use App\Models\ItemMatch;
use App\Services\MatchService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class MatchController extends Controller
{
    public function __construct(private readonly MatchService $matches) {}

    public function index(Item $item): JsonResponse
    {
        Gate::authorize('viewMatches', $item);

        return ApiResponse::success(MatchResource::collection($this->matches->recalculate($item)));
    }

    public function destroy(Item $item, ItemMatch $match): Response
    {
        Gate::authorize('viewMatches', $item);
        abort_unless((string) $match->source_item_id === (string) $item->getKey(), 404);
        $this->matches->dismiss($match);

        return response()->noContent();
    }
}
