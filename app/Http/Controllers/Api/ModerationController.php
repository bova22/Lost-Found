<?php

namespace App\Http\Controllers\Api;

use App\Enums\ReportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Interactions\ModerationDecisionRequest;
use App\Http\Resources\ItemResource;
use App\Http\Resources\ModerationLogResource;
use App\Http\Resources\ReportResource;
use App\Models\Item;
use App\Models\ModerationLog;
use App\Models\Report;
use App\Services\ModerationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ModerationController extends Controller
{
    public function __construct(private readonly ModerationService $moderation) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Report::class);
        $filters = $request->validate(['status' => ['sometimes', Rule::enum(ReportStatus::class)], 'page' => ['sometimes', 'integer', 'min:1']]);
        $reports = Report::query()->where('status', $filters['status'] ?? 'open')->with(['reporter', 'item.user', 'item.category', 'item.district', 'item.metroStation', 'item.photos'])->orderBy('created_at')->orderBy('id')->paginate(12)->withQueryString();

        return ApiResponse::paginated($reports, ReportResource::class);
    }

    public function update(ModerationDecisionRequest $request, Report $report): JsonResponse
    {
        Gate::authorize('update', $report);
        $report = $this->moderation->decide($request->user(), $report, $request->validated());

        return ApiResponse::success(new ReportResource($report->load(['reporter', 'item.user', 'item.category', 'item.district', 'item.metroStation', 'item.photos'])));
    }

    public function restore(Request $request, Item $item): JsonResponse
    {
        Gate::authorize('moderate', $item);
        $data = $request->validate(['note' => ['required', 'string', 'max:1000']]);
        $item = $this->moderation->restore($request->user(), $item, $data['note']);

        return ApiResponse::success(new ItemResource($item->load(['user', 'category', 'district', 'metroStation', 'photos'])));
    }

    public function logs(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $logs = ModerationLog::query()->with('moderator:id,name')->orderByDesc('created_at')->orderByDesc('id')->paginate(12)->withQueryString();

        return ApiResponse::paginated($logs, ModerationLogResource::class);
    }

    public function metrics(): JsonResponse
    {
        $published = Item::published();
        $publishedCount = (clone $published)->count();
        $withMatches = (clone $published)->whereHas('matches', fn ($matches) => $matches->where('score', '>=', 45)->whereNull('dismissed_at')->whereHas('candidateItem', fn ($items) => $items->published()))->count();
        $withResponses = (clone $published)->whereHas('responses')->count();
        $firstResponses = DB::table('responses')->selectRaw('item_id, MIN(created_at) as first_response_at')->groupBy('item_id');
        $delays = DB::table('items')->joinSub($firstResponses, 'first_responses', fn ($join) => $join->on('items.id', '=', 'first_responses.item_id'))
            ->whereNull('items.deleted_at')->whereNotNull('items.published_at')->get(['items.published_at', 'first_responses.first_response_at'])
            ->map(fn ($row) => max(0, strtotime($row->first_response_at) - strtotime($row->published_at)))->sort()->values();
        $count = $delays->count();
        $median = $count === 0 ? null : ($count % 2 ? $delays[intdiv($count, 2)] : ($delays[$count / 2 - 1] + $delays[$count / 2]) / 2);
        $reports = Report::count();

        return ApiResponse::success([
            'published_lost' => (clone $published)->where('type', 'lost')->count(),
            'published_found' => (clone $published)->where('type', 'found')->count(),
            'published_total' => $publishedCount,
            'items_with_matches' => $withMatches,
            'match_share' => $publishedCount ? round($withMatches / $publishedCount, 4) : 0,
            'items_with_responses' => $withResponses,
            'response_share' => $publishedCount ? round($withResponses / $publishedCount, 4) : 0,
            'returned_count' => Item::query()->where('status', 'closed')->where('resolution', 'returned')->count(),
            'owner_found_count' => Item::query()->where('status', 'closed')->where('resolution', 'owner_found')->count(),
            'median_first_response_seconds' => $median,
            'reports_total' => $reports,
            'confirmed_report_share' => $reports ? round(Report::query()->where('status', 'resolved')->count() / $reports, 4) : 0,
            'scope' => 'All current database records, including local seed data; pilot cohort filtering is not included in MVP.',
        ]);
    }
}
