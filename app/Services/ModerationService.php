<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\ReportStatus;
use App\Models\Item;
use App\Models\ModerationLog;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ModerationService
{
    public function __construct(private readonly MatchService $matches) {}

    public function decide(User $moderator, Report $report, array $data): Report
    {
        return DB::transaction(function () use ($moderator, $report, $data) {
            // Lifecycle and interaction services lock the target item first.
            $item = Item::withTrashed()->lockForUpdate()->findOrFail($report->item_id);
            $report = Report::query()->lockForUpdate()->findOrFail($report->id);
            Gate::forUser($moderator)->authorize('update', $report);
            abort_unless($report->status === ReportStatus::Open, 409);
            $before = $item->status->value;
            $didHide = false;
            if ($data['hide_item'] ?? false) {
                abort_if($item->trashed(), 409);
                abort_unless($data['status'] === 'resolved', 422);
                $didHide = $item->status !== ItemStatus::Hidden;
                abort_unless($item->status === ItemStatus::Published || $item->status === ItemStatus::Hidden, 409);
                $item->forceFill(['status' => ItemStatus::Hidden])->save();
            }
            $report->forceFill(['status' => ReportStatus::from($data['status']), 'moderator_id' => $moderator->id, 'moderator_note' => $data['moderator_note'], 'resolved_at' => now()])->save();
            $log = new ModerationLog;
            $log->forceFill([
                'moderator_id' => $moderator->id, 'item_id' => $item->id, 'report_id' => $report->id,
                'action' => $didHide ? 'report_resolved_item_hidden' : 'report_'.$data['status'],
                'details_json' => ['item_status_before' => $before, 'item_status_after' => $item->status->value, 'report_status' => $data['status'], 'note' => $data['moderator_note']],
            ])->save();
            if ($item->status->value !== $before) {
                $this->matches->refreshAffected($item);
            }

            return $report;
        }, 3);
    }

    public function restore(User $moderator, Item $item, string $note): Item
    {
        return DB::transaction(function () use ($moderator, $item, $note) {
            $item = Item::query()->lockForUpdate()->findOrFail($item->id);
            Gate::forUser($moderator)->authorize('moderate', $item);
            abort_unless($item->status === ItemStatus::Hidden, 409);
            $owner = User::query()->lockForUpdate()->findOrFail($item->user_id);
            $item->setRelation('user', $owner);
            $contactField = $item->contact_method->value;
            if (! $item->photos()->exists() || ! filled($owner->{$contactField})) {
                throw ValidationException::withMessages(['item' => 'Для публикации нужны фотография и заполненный контакт автора.']);
            }
            $item->forceFill(['status' => ItemStatus::Published, 'published_at' => $item->published_at ?? now()])->save();
            $log = new ModerationLog;
            $log->forceFill(['moderator_id' => $moderator->id, 'item_id' => $item->id, 'report_id' => null, 'action' => 'item_restored', 'details_json' => ['item_status_before' => 'hidden', 'item_status_after' => 'published', 'note' => $note]])->save();
            $this->matches->refreshAffected($item);

            return $item;
        }, 3);
    }
}
