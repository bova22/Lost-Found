<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Interactions\StoreReportRequest;
use App\Http\Resources\ReportResource;
use App\Models\Item;
use App\Services\ReportService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    public function store(StoreReportRequest $request, Item $item): JsonResponse
    {
        $report = $this->reports->create($request->user(), $item, $request->validated());

        return ApiResponse::success(new ReportResource($report->load(['reporter', 'item.user', 'item.category', 'item.district', 'item.metroStation', 'item.photos'])), 201);
    }
}
