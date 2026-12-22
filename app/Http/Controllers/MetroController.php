<?php

namespace App\Http\Controllers;

use App\Models\MetroStation;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MetroController extends Controller
{
    public function __invoke(Request $request): View
    {
        $type = $request->query('type', 'all');
        abort_unless(in_array($type, ['all', 'lost', 'found'], true), 404);

        $lines = config('metro');
        $listings = fn ($query) => $query->published()
            ->when($type !== 'all', fn ($query) => $query->where('type', $type));

        $stations = MetroStation::active()->orderBy('sort_order')->orderBy('id')
            ->withCount(['items as total' => $listings])->get()->keyBy('slug');

        $selected = $request->query->has('station')
            ? $stations->firstWhere('id', '===', filter_var($request->query('station'), FILTER_VALIDATE_INT))
            : $stations->sortByDesc('total')->first();
        abort_if($request->query->has('station') && ! $selected, 404);

        $items = $selected
            ? $listings($selected->items())->with('photos')->latest('published_at')->latest('id')->limit(4)->get()
            : collect();

        return view('metro', compact('lines', 'stations', 'type', 'selected', 'items'));
    }
}
