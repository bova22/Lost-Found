<?php

namespace App\Http\Controllers\Api;

use App\Enums\ResponseStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Interactions\StoreResponseRequest;
use App\Http\Requests\Interactions\UpdateResponseRequest;
use App\Http\Resources\ResponseResource;
use App\Models\Item;
use App\Models\ItemResponse;
use App\Services\ResponseService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ResponseController extends Controller
{
    public function __construct(private readonly ResponseService $responses) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['direction' => ['sometimes', Rule::in(['incoming', 'outgoing'])], 'status' => ['sometimes', Rule::enum(ResponseStatus::class)], 'page' => ['sometimes', 'integer', 'min:1']]);
        $query = ItemResponse::query()->with(['responder', 'item.user', 'item.category', 'item.district', 'item.metroStation', 'item.photos']);
        $query->mailbox($request->user(), ($filters['direction'] ?? 'incoming') === 'outgoing');
        $query->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']));

        return ApiResponse::paginated($query->orderByDesc('created_at')->orderByDesc('id')->paginate(12)->withQueryString(), ResponseResource::class);
    }

    public function store(StoreResponseRequest $request, Item $item): JsonResponse
    {
        $response = $this->responses->create($request->user(), $item, $request->validated('message'));

        return ApiResponse::success(new ResponseResource($response->load(['responder', 'item.user', 'item.category', 'item.district', 'item.metroStation', 'item.photos'])), 201);
    }

    public function update(UpdateResponseRequest $request, ItemResponse $response): JsonResponse
    {
        Gate::authorize('update', $response);
        $response = $this->responses->update($request->user(), $response, $request->validated('status'));

        return ApiResponse::success(new ResponseResource($response->load(['responder', 'item.user', 'item.category', 'item.district', 'item.metroStation', 'item.photos'])));
    }
}
