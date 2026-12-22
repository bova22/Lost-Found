<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\Item;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class CatalogService
{
    public const PER_PAGE = 12;

    // Select only the public author projection; contacts never enter catalog data.
    public const RELATIONS = ['user:id,name', 'category', 'district', 'metroStation', 'photos'];

    public function paginate(array $filters = []): LengthAwarePaginator
    {
        $query = Item::query()->published()->with(self::RELATIONS)->select('items.*');
        $type = $filters['type'] ?? 'all';
        $type = $type instanceof ItemType ? $type->value : $type;

        if (in_array($type, [ItemType::Lost->value, ItemType::Found->value], true)) {
            $query->where('items.type', $type);
        }

        foreach (['category_id', 'district_id', 'metro_station_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where('items.'.$field, $filters[$field]);
            }
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('items.event_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('items.event_date', '<=', $filters['date_to']);
        }

        if (array_key_exists('has_photo', $filters) && $filters['has_photo'] !== null) {
            (bool) $filters['has_photo'] ? $query->whereHas('photos') : $query->whereDoesntHave('photos');
        }

        $term = trim((string) ($filters['q'] ?? ''));
        $hasFullText = false;

        if ($term !== '') {
            $hasFullText = $this->search($query, $term);
        }

        $sort = $filters['sort'] ?? 'newest';

        if ($sort === 'relevance' && $hasFullText) {
            $query->orderByDesc('search_relevance');
        }

        if ($sort === 'oldest') {
            $query->orderBy('items.published_at')->orderBy('items.id');
        } else {
            $query->orderByDesc('items.published_at')->orderByDesc('items.id');
        }

        return $query->paginate(self::PER_PAGE, ['*'], 'page', (int) ($filters['page'] ?? 1))
            ->appends(Arr::except($filters, ['page']));
    }

    public function mine(User $user, array $filters = []): LengthAwarePaginator
    {
        $query = Item::query()->where('items.user_id', $user->getKey())->with(self::RELATIONS);

        if (isset($filters['status'])) {
            $status = $filters['status'];
            $query->where('items.status', $status instanceof ItemStatus ? $status->value : $status);
        }

        return $query->orderByDesc('items.created_at')->orderByDesc('items.id')
            ->paginate(self::PER_PAGE, ['items.*'], 'page', (int) ($filters['page'] ?? 1))
            ->appends(Arr::except($filters, ['page']));
    }

    /** Returns whether a production full-text relevance projection was added. */
    private function search(Builder $query, string $term): bool
    {
        $columns = ['items.title', 'items.description', 'items.brand', 'items.distinctive_features'];
        $driver = $query->getConnection()->getDriverName();
        $pattern = $this->likePattern($term);

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $match = 'MATCH(items.title, items.description, items.brand, items.distinctive_features) AGAINST (? IN NATURAL LANGUAGE MODE)';
            $tokens = preg_split('/[^\p{L}\p{N}_]+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            // FULLTEXT may omit tokens below the configured index minimum. Four
            // characters covers both default InnoDB (3) and legacy/MyISAM (4).
            $shortTokens = array_values(array_unique(array_filter($tokens, static fn (string $token): bool => mb_strlen($token) < 4)));
            $query->selectRaw($match.' AS search_relevance', [$term]);
            $query->where(function (Builder $search) use ($match, $term, $pattern, $columns, $shortTokens): void {
                $search->whereRaw($match.' > 0', [$term])
                    ->orWhereRaw("items.color LIKE ? ESCAPE '!'", [$pattern]);

                foreach ($shortTokens as $token) {
                    $tokenPattern = $this->likePattern($token);

                    foreach ($columns as $column) {
                        $search->orWhereRaw($column." LIKE ? ESCAPE '!'", [$tokenPattern]);
                    }
                }
            });

            return true;
        }

        // SQLite is an isolated test harness, not a substitute production search
        // engine. Keep LIKE fallback, with Unicode folding for Russian test data.
        $unicodeSqlite = $driver === 'sqlite';

        if ($unicodeSqlite) {
            $query->getConnection()->getPdo()->sqliteCreateFunction(
                'minskfound_lower',
                static fn (?string $value): string => mb_strtolower($value ?? '', 'UTF-8'),
                1,
            );
            $pattern = $this->likePattern(mb_strtolower($term, 'UTF-8'));
        }

        $query->where(function (Builder $search) use ($columns, $pattern, $unicodeSqlite): void {
            foreach ([...$columns, 'items.color'] as $column) {
                $expression = $unicodeSqlite ? 'minskfound_lower('.$column.')' : $column;
                $search->orWhereRaw($expression." LIKE ? ESCAPE '!'", [$pattern]);
            }
        });

        return false;
    }

    private function likePattern(string $term): string
    {
        // SQL values are bound; escape LIKE metacharacters independently so a
        // user searching "%" or "_" cannot silently match the whole catalog.
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
    }
}
