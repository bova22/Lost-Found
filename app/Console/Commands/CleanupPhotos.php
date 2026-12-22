<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\ItemPhoto;
use App\Services\PhotoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CleanupPhotos extends Command
{
    protected $signature = 'minskfound:photos:cleanup {--apply : Actually remove expired photo rows and orphan files} {--grace-hours=24 : Minimum age of unreferenced files} {--retention-days=30 : Retention after soft delete}';
    protected $description = 'Безопасная очистка фото: по умолчанию только отчёт; --apply применяет изменения.';

    public function handle(PhotoService $photos): int
    {
        $hours = filter_var($this->option('grace-hours'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $days = filter_var($this->option('retention-days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $hours || ! $days) {
            $this->error('Периоды должны быть положительными целыми числами.');
            return self::INVALID;
        }
        $cutoff = now()->subDays($days);
        $apply = (bool) $this->option('apply');
        $expired = 0;
        ItemPhoto::query()->whereHas('item', fn ($items) => $items->withTrashed()->whereNotNull('deleted_at')->where('deleted_at', '<', $cutoff))->chunkById(100, function ($rows) use (&$expired, $apply, $cutoff, $photos) {
            foreach ($rows as $row) {
                $expired++;
                if (! $apply) {
                    continue;
                }
                DB::transaction(function () use ($row, $cutoff, $photos) {
                    $item = Item::withTrashed()->lockForUpdate()->find($row->item_id);
                    if (! $item || ! $item->trashed() || $item->deleted_at >= $cutoff) {
                        return;
                    }
                    $photo = ItemPhoto::query()->lockForUpdate()->find($row->id);
                    if ($photo && $photo->disk === 'item_photos') {
                        $path = $photo->path;
                        $photo->delete();
                        DB::afterCommit(fn () => $photos->cleanupUnreferenced([$path]));
                    }
                });
            }
        });
        $disk = Storage::disk('item_photos');
        $orphaned = 0;
        foreach ($disk->allFiles() as $path) {
            // Never let a malformed legacy path select unrelated filesystem data.
            if (! preg_match('/^[0-9a-f-]{36}\.webp$/i', $path) || $disk->lastModified($path) > now()->subHours($hours)->timestamp || ItemPhoto::query()->where('disk', 'item_photos')->where('path', $path)->exists()) {
                continue;
            }
            $orphaned++;
            if ($apply) {
                $photos->cleanupUnreferenced([$path]);
            }
        }
        $this->line(json_encode(['mode' => $apply ? 'apply' : 'dry-run', 'expired_photo_rows' => $expired, 'orphan_files' => $orphaned, 'retention_days' => $days, 'grace_hours' => $hours], JSON_PRETTY_PRINT));
        return self::SUCCESS;
    }
}
