<?php

namespace App\Http\Controllers;

use App\Enums\ItemType;
use App\Models\Category;
use App\Models\District;
use App\Models\Item;
use Illuminate\View\View;

class StatisticsController extends Controller
{
    public function __invoke(string $group = 'categories'): View
    {
        $byDistrict = $group === 'districts';
        $column = $byDistrict ? 'district_id' : 'category_id';
        $names = ($byDistrict ? District::query() : Category::query())->pluck('name', 'id');
        $counts = Item::published()->select($column, 'type')->selectRaw('COUNT(*) AS amount')
            ->groupBy($column, 'type')->get()->groupBy($column);

        $rows = $counts->map(function ($items, $id) use ($names) {
            return [
                'id' => $id,
                'name' => $names->get($id, 'Указано только метро'),
                'lost' => $items->firstWhere('type', ItemType::Lost)?->amount ?? 0,
                'found' => $items->firstWhere('type', ItemType::Found)?->amount ?? 0,
                'total' => $items->sum('amount'),
            ];
        })->sortByDesc('total');

        return view('statistics', compact('rows', 'byDistrict', 'column'));
    }
}
