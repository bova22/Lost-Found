<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\ReportStatus;
use App\Models\Item;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public function create(User $user, Item $item, array $data): Report
    {
        try {
            return DB::transaction(function () use ($user, $item, $data) {
                $item = Item::query()->lockForUpdate()->findOrFail($item->id);
                abort_unless($item->status === ItemStatus::Published, 404);
                abort_if(Report::query()->where('item_id', $item->id)->where('reporter_id', $user->id)->where('status', ReportStatus::Open->value)->exists(), 409);
                $report = new Report;
                $report->forceFill(['item_id' => $item->id, 'reporter_id' => $user->id, 'reason' => $data['reason'], 'comment' => $data['comment'] ?? null, 'status' => ReportStatus::Open])->save();

                return $report;
            }, 3);
        } catch (QueryException $exception) {
            if ($exception instanceof \Illuminate\Database\UniqueConstraintViolationException) {
                abort(409);
            }
            throw $exception;
        }
    }
}
