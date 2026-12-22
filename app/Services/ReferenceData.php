<?php

namespace App\Services;

use App\Models\Category;
use App\Models\District;
use App\Models\MetroStation;

class ReferenceData
{
    /** Keep Blade options and the public API on the same active dictionaries. */
    public function lists(): array
    {
        return [
            'categories' => Category::active()->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'slug']),
            'districts' => District::active()->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'slug']),
            'metro_stations' => MetroStation::active()->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'slug', 'line', 'district_id']),
        ];
    }
}
