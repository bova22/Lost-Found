<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\ItemMatch;
use App\Services\MatchService;
use Illuminate\Console\Command;

class RebuildMatches extends Command
{
    protected $signature = 'minskfound:matches:rebuild {--item= : Recalculate one item, including its incoming matches} {--chunk=100 : Batch size}';
    protected $description = 'Пересчитать объяснимые совпадения; сохранить отклонённые пары.';

    public function handle(MatchService $matches): int
    {
        if ($this->option('item') !== null) {
            $id = filter_var($this->option('item'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! $id || ! $item = Item::withTrashed()->find($id)) {
                $this->error('Объявление не найдено.');
                return self::FAILURE;
            }
            $matches->refreshAffected($item);
            $this->info('Совпадения объявления пересчитаны.');
            return self::SUCCESS;
        }
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if (! $chunk) {
            $this->error('Размер порции должен быть от 1 до 500.');
            return self::INVALID;
        }
        ItemMatch::query()->whereNull('dismissed_at')->where(fn ($query) => $query->whereDoesntHave('sourceItem', fn ($items) => $items->published())->orWhereDoesntHave('candidateItem', fn ($items) => $items->published()))->delete();
        $count = 0;
        Item::published()->chunkById($chunk, function ($items) use ($matches, &$count) {
            foreach ($items as $item) {
                $matches->recalculate($item);
                $count++;
            }
        });
        $this->info("Пересчитано объявлений: {$count}. Лимит на источник: 200 кандидатов / 20 активных пар.");
        return self::SUCCESS;
    }
}
