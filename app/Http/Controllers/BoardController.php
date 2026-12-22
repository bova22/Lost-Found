<?php

namespace App\Http\Controllers;

use App\Enums\ItemStatus;
use App\Enums\ResponseStatus;
use App\Http\Requests\Items\CatalogRequest;
use App\Models\Favorite;
use App\Models\Item;
use App\Models\ItemMatch;
use App\Services\CatalogService;
use App\Services\ReferenceData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class BoardController extends Controller
{
    public function index(CatalogRequest $request, CatalogService $catalog, ReferenceData $references): View
    {
        $filters = array_filter($request->validated(), fn ($value) => $value !== null && $value !== '');
        $items = $catalog->paginate($filters);
        $items->withPath(route('catalog'));
        $favorites = $this->savedIds($request, $items->pluck('id')->all());

        return view('frontend', compact('items', 'filters', 'favorites') + $references->lists());
    }

    public function show(Request $request, Item $item): View
    {
        abort_unless(Gate::allows('view', $item), 404);
        $item->load(CatalogService::RELATIONS);
        $favorites = $this->savedIds($request, [$item->id]);

        $activeResponse = Gate::allows('revealContact', $item)
            ? $item->responses()->where('responder_id', $request->user()->id)
                ->where('status', '!=', ResponseStatus::Rejected)->first(['id', 'status'])
            : null;
        if (Gate::allows('viewMatches', $item)) {
            $item->loadCount('responses');
        }

        return view('item', compact('item', 'favorites', 'activeResponse'));
    }
public function accountStart()
{
    $intended = session()->pull('url.intended', '');
    $path = parse_url($intended, PHP_URL_PATH);

    if ($path === '/create') {
        parse_str((string) parse_url($intended, PHP_URL_QUERY), $params);

        return to_route('items.create', array_filter([
            'type' => ($params['type'] ?? '') === 'found' ? 'found' : null,
            'station' => filter_var($params['station'] ?? null, FILTER_VALIDATE_INT),
        ]));
    }

    if (is_string($path) && preg_match('~^/(?:create|favorites|profile|responses|matches(?:/[0-9]+(?:/compare/[0-9]+)?)?|admin/feedback)$~D', $path)) {
        return redirect($path);
    }

    return to_route('profile');
}
    public function create(ReferenceData $references): View
    {
        return view('create', $references->lists());
    }

    public function profile(Request $request, CatalogService $catalog): View
    {
        $items = $catalog->mine($request->user(), ['page' => $this->page($request)]);
        $favorites = $this->savedIds($request, $items->pluck('id')->all());

        return view('account', compact('items', 'favorites'));
    }

    public function favorites(Request $request): View
    {
        $items = Item::published()->whereHas('favorites', fn ($query) => $query->where('user_id', $request->user()->id))
            ->with(CatalogService::RELATIONS)->orderByDesc('published_at')->orderByDesc('id')
            ->paginate(CatalogService::PER_PAGE, ['*'], 'page', $this->page($request));
        $favorites = $items->pluck('id')->all();

        return view('account', compact('items', 'favorites'));
    }

    public function matches(Request $request, ?Item $item = null): View
    {
        if ($item) {
            Gate::authorize('viewMatches', $item);
        }

        // ItemService refreshes both directions when a listing changes. Read only visible pairs.
        $matches = ItemMatch::query()
            ->whereNull('dismissed_at')
            ->whereHas('sourceItem', fn ($q) => $q->published()->where('user_id', $request->user()->id))
            ->when($item, fn ($q) => $q->where('source_item_id', $item->id))
            ->whereHas('candidateItem', fn ($q) => $q->published())
            ->with(['sourceItem', 'candidateItem' => fn ($q) => $q->with(CatalogService::RELATIONS)])
            ->orderByDesc('score')->orderBy('date_difference')->orderByDesc('id')
            ->paginate(CatalogService::PER_PAGE, ['*'], 'page', $this->page($request));

        return view('matches', compact('matches', 'item'));
    }

    public function compare(Request $request, Item $item, ItemMatch $match): View
    {
        Gate::authorize('viewMatches', $item);
        abort_unless($item->status === ItemStatus::Published
            && $match->source_item_id === $item->id && ! $match->dismissed_at, 404);

        $item->load(CatalogService::RELATIONS);
        $candidate = $match->candidateItem()->published()->with(CatalogService::RELATIONS)->firstOrFail();
        $favorites = $this->savedIds($request, [$candidate->id]);
        $weights = config('matching.weights');

        return view('compare', compact('item', 'candidate', 'match', 'favorites', 'weights'));
    }

    private function savedIds(Request $request, array $ids): array
    {
        if (! $request->user()) {
            return [];
        }

        return Favorite::where('user_id', $request->user()->id)
            ->whereIn('item_id', $ids)->pluck('item_id')->all();
    }

    private function page(Request $request): int
    {
        return max(1, min(1000000, $request->integer('page', 1)));
    }
}
