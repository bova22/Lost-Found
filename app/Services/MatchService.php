<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\Item;
use App\Models\ItemMatch;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class MatchService
{
    private readonly array $settings;

    private readonly array $colorGroups;

    private readonly array $commonFeatureWords;

    public function __construct(private readonly TextNormalizer $normalizer, ?array $settings = null)
    {
        $this->settings = $settings ?? config('matching');
        $colors = [];

        foreach ($this->settings['color_synonyms'] as $group => $synonyms) {
            foreach ($synonyms as $synonym) {
                $colors[$this->normalizer->normalize($synonym)] = $group;
            }
        }

        $this->colorGroups = $colors;
        $this->commonFeatureWords = array_fill_keys(array_map(
            fn (string $word): string => $this->normalizer->normalize($word),
            $this->settings['features']['common_words'],
        ), true);
    }

    /**
     * Pure scoring once the category relation is loaded. Both directed orientations
     * describe the same physical found-minus-lost pair and receive identical evidence.
     *
     * @return array{eligible: bool, score: float, level: ?string, reasons: array, breakdown: array, date_difference: ?int}
     */
    public function score(Item $source, Item $candidate): array
    {
        $sourceDate = $this->eventDate($source);
        $candidateDate = $this->eventDate($candidate);
        $difference = $sourceDate && $candidateDate
            ? abs((int) $sourceDate->diffInDays($candidateDate, false))
            : null;
        $breakdown = array_fill_keys(['category', 'date', 'place', 'keywords', 'color', 'brand', 'features'], 0.0);
        $ineligible = [
            'eligible' => false,
            'score' => 0.0,
            'level' => null,
            'reasons' => [],
            'breakdown' => $breakdown,
            'date_difference' => $difference,
        ];
        $sourceType = ItemType::tryFrom($this->enumValue($source->type));
        $candidateType = ItemType::tryFrom($this->enumValue($candidate->type));

        if (! $this->isPublished($source) || ! $this->isPublished($candidate)
            || ($source->getKey() !== null && (string) $source->getKey() === (string) $candidate->getKey())
            || $source->category_id === null || $candidate->category_id === null
            || (string) $source->category_id !== (string) $candidate->category_id
            || $sourceType === null || $candidateType !== $sourceType->opposite()
            || $sourceDate === null || $candidateDate === null) {
            return $ineligible;
        }

        $lostDate = $sourceType === ItemType::Lost ? $sourceDate : $candidateDate;
        $foundDate = $sourceType === ItemType::Found ? $sourceDate : $candidateDate;
        $physicalDifference = (int) $lostDate->diffInDays($foundDate, false);
        $before = (int) $this->settings['date_window']['found_before_lost_days'];
        $after = $this->windowDays($source);

        if ($physicalDifference < -$before || $physicalDifference > $after) {
            return $ineligible;
        }

        $reasons = [];
        $breakdown['category'] = (float) $this->settings['weights']['category'];
        $this->addReason($reasons, 'category', 'Одинаковая категория', $breakdown['category'], [
            'category_id' => (int) $source->category_id,
        ]);

        foreach ($this->settings['date_bands'] as $band) {
            if ($difference <= $band['max_days']) {
                $breakdown['date'] = (float) $band['points'];
                break;
            }
        }

        $this->addReason($reasons, 'date', 'Близкие даты события', $breakdown['date'], [
            'difference_days' => $difference,
            'found_minus_lost_days' => $physicalDifference,
            'allowed_range' => [-$before, $after],
        ]);

        [$breakdown['place'], $placeLabel, $placeDetail] = $this->placeScore($source, $candidate);
        $this->addReason($reasons, 'place', $placeLabel, $breakdown['place'], $placeDetail);

        $sourceKeywords = $this->keywordTokens($source);
        $candidateKeywords = $this->keywordTokens($candidate);
        $commonKeywords = $this->intersection($sourceKeywords, $candidateKeywords);
        $unionSize = count(array_unique([...$sourceKeywords, ...$candidateKeywords]));
        $breakdown['keywords'] = $unionSize === 0 ? 0.0 : round(
            $this->settings['weights']['keywords'] * count($commonKeywords) / $unionSize,
            2,
        );
        $this->addReason($reasons, 'keywords', 'Общие ключевые слова', $breakdown['keywords'], [
            'intersection' => count($commonKeywords),
            'union' => $unionSize,
            'common_tokens' => $commonKeywords,
        ]);

        $sourceColor = $this->normalizer->normalize((string) $source->color);
        $candidateColor = $this->normalizer->normalize((string) $candidate->color);
        $colorDetail = [];

        if ($sourceColor !== '' && $sourceColor === $candidateColor) {
            $breakdown['color'] = (float) $this->settings['color_scores']['exact'];
            $colorDetail = ['basis' => 'exact', 'value' => $sourceColor];
        } elseif ($sourceColor !== '' && $candidateColor !== ''
            && isset($this->colorGroups[$sourceColor], $this->colorGroups[$candidateColor])
            && $this->colorGroups[$sourceColor] === $this->colorGroups[$candidateColor]) {
            $breakdown['color'] = (float) $this->settings['color_scores']['group'];
            $colorDetail = ['basis' => 'group', 'group' => $this->colorGroups[$sourceColor]];
        }

        $this->addReason($reasons, 'color', 'Совпадает цвет', $breakdown['color'], $colorDetail);

        $sourceBrand = $this->normalizer->normalize((string) $source->brand);
        $candidateBrand = $this->normalizer->normalize((string) $candidate->brand);
        $brandDetail = [];

        if ($sourceBrand !== '' && $sourceBrand === $candidateBrand) {
            $breakdown['brand'] = (float) $this->settings['brand_scores']['exact'];
            $brandDetail = ['basis' => 'exact', 'value' => $sourceBrand];
        } elseif (mb_strlen($sourceBrand, 'UTF-8') >= $this->settings['brand_substring_min_length']
            && mb_strlen($candidateBrand, 'UTF-8') >= $this->settings['brand_substring_min_length']
            && (str_contains($sourceBrand, $candidateBrand) || str_contains($candidateBrand, $sourceBrand))) {
            $breakdown['brand'] = (float) $this->settings['brand_scores']['substring'];
            $brandDetail = [
                'basis' => 'substring',
                'value' => mb_strlen($sourceBrand, 'UTF-8') <= mb_strlen($candidateBrand, 'UTF-8')
                    ? $sourceBrand : $candidateBrand,
            ];
        }

        $this->addReason($reasons, 'brand', 'Совпадает бренд', $breakdown['brand'], $brandDetail);

        $commonFeatures = $this->intersection($this->featureTokens($source), $this->featureTokens($candidate));
        $breakdown['features'] = (float) min(
            $this->settings['features']['max_points'],
            count($commonFeatures) * $this->settings['features']['points_per_token'],
        );
        $this->addReason($reasons, 'features', 'Общие отличительные признаки', $breakdown['features'], [
            'common_tokens' => $commonFeatures,
            'matched_token_count' => count($commonFeatures),
            'points_per_token' => $this->settings['features']['points_per_token'],
            'max_points' => $this->settings['features']['max_points'],
        ]);

        $total = round(min(100, max(0, array_sum($breakdown))), 2);

        return [
            'eligible' => true,
            'score' => $total,
            'level' => $this->level($total),
            'reasons' => $reasons,
            'breakdown' => $breakdown,
            'date_difference' => $difference,
        ];
    }

    /** @return Collection<int, ItemMatch> Only the best twenty undismissed, currently public pairs. */
    public function recalculate(Item $source): Collection
    {
        return DB::transaction(function () use ($source): Collection {
            $current = Item::withTrashed()->with('category')->whereKey($source->getKey())->lockForUpdate()->first();

            if ($current === null || ! $this->isPublished($current)) {
                $this->removeActiveBothDirections((int) $source->getKey());

                return new Collection;
            }

            // The item row is also the mutex used by dismiss and ItemService.
            $existing = ItemMatch::query()->where('source_item_id', $current->getKey())->get()
                ->keyBy('candidate_item_id');
            $candidates = $this->candidateQuery($current)->with('category')
                ->orderByDesc('published_at')->orderByDesc('id')
                ->limit($this->settings['limits']['candidates'])->get();
            $scored = [];
            $changedDismissedIds = [];

            foreach ($candidates as $candidate) {
                $result = $this->score($current, $candidate);
                $fingerprint = $this->fingerprint($current, $candidate);
                $old = $existing->get($candidate->getKey());
                $unchanged = $old === null || $old->matching_fingerprint === null
                    || hash_equals($old->matching_fingerprint, $fingerprint);
                $dismissedAt = $unchanged ? $old?->dismissed_at : null;

                if ($old?->dismissed_at !== null && ! $unchanged) {
                    $changedDismissedIds[] = $old->getKey();
                }

                if ($result['eligible'] && $result['score'] >= $this->settings['thresholds']['store']) {
                    $scored[] = [
                        'candidate' => $candidate,
                        'result' => $result,
                        'fingerprint' => $fingerprint,
                        'dismissed_at' => $dismissedAt,
                    ];
                }
            }

            usort($scored, function (array $left, array $right): int {
                return ($right['result']['score'] <=> $left['result']['score'])
                    ?: ($left['result']['date_difference'] <=> $right['result']['date_difference'])
                    ?: strcmp($this->publishedAt($right['candidate']), $this->publishedAt($left['candidate']))
                    ?: ($right['candidate']->getKey() <=> $left['candidate']->getKey());
            });
            $selected = [];
            $persist = [];

            foreach ($scored as $pair) {
                if ($pair['dismissed_at'] !== null) {
                    // A tombstone does not consume an active slot, but its evidence can be refreshed.
                    $persist[] = $pair;
                } elseif (count($selected) < $this->settings['limits']['active_matches']) {
                    $selected[] = (int) $pair['candidate']->getKey();
                    $persist[] = $pair;
                }
            }

            // Content changes can invalidate a previous dismissal. If the changed pair
            // no longer reaches the threshold/top twenty, it must not retain stale evidence.
            if ($changedDismissedIds !== []) {
                $obsolete = ItemMatch::query()->whereIn('id', $changedDismissedIds);

                if ($persist !== []) {
                    $obsolete->whereNotIn('candidate_item_id', array_map(
                        fn (array $pair): int => (int) $pair['candidate']->getKey(),
                        $persist,
                    ));
                }

                $obsolete->delete();
            }

            if ($persist !== []) {
                $now = now();
                $rows = array_map(fn (array $pair): array => [
                    'source_item_id' => $current->getKey(),
                    'candidate_item_id' => $pair['candidate']->getKey(),
                    'score' => $pair['result']['score'],
                    'level' => $pair['result']['level'],
                    'reasons_json' => json_encode($pair['result']['reasons'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'breakdown' => json_encode($pair['result']['breakdown'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'date_difference' => $pair['result']['date_difference'],
                    'algorithm_version' => $this->settings['version'],
                    'matching_fingerprint' => $pair['fingerprint'],
                    'dismissed_at' => $pair['dismissed_at'],
                    'calculated_at' => $now,
                ], $persist);
                ItemMatch::query()->upsert($rows, ['source_item_id', 'candidate_item_id'], [
                    'score', 'level', 'reasons_json', 'breakdown', 'date_difference', 'algorithm_version',
                    'matching_fingerprint', 'dismissed_at', 'calculated_at', 'updated_at',
                ]);
            }

            $stale = ItemMatch::query()->where('source_item_id', $current->getKey())->whereNull('dismissed_at');

            if ($selected !== []) {
                $stale->whereNotIn('candidate_item_id', $selected);
            }

            $stale->delete();

            return $this->activeMatches($current, $selected);
        }, 3);
    }

    /**
     * Synchronous MVP: never truncate old incoming IDs, or edits leave stale pairs.
     * New discovery is bounded to the 200 freshest eligible opposite sources.
     * Nested transactions participate in the caller's ItemService transaction.
     */
    public function refreshAffected(Item $changed): void
    {
        DB::transaction(function () use ($changed): void {
            $id = (int) $changed->getKey();
            $current = Item::withTrashed()->with('category')->whereKey($id)->lockForUpdate()->first();
            $oldSources = ItemMatch::query()->where('candidate_item_id', $id)
                ->distinct()->pluck('source_item_id')->all();
            $newSources = $current !== null && $this->isPublished($current)
                ? $this->candidateQuery($current)->orderByDesc('published_at')->orderByDesc('id')
                    ->limit($this->settings['limits']['new_affected_sources'])->pluck('id')->all()
                : [];
            $sourceIds = array_values(array_unique([$id, ...$oldSources, ...$newSources]));

            if ($current === null || ! $this->isPublished($current)) {
                $this->removeActiveBothDirections($id);
            }

            // Chunk only the ID lookup, not old-source processing (SQLite also has a parameter limit).
            foreach (array_chunk($sourceIds, 200) as $chunk) {
                $sources = Item::withTrashed()->with('category')->whereIn('id', $chunk)->get()->keyBy('id');

                foreach ($chunk as $sourceId) {
                    $source = $sources->get($sourceId);

                    if ($source !== null) {
                        $this->recalculate($source);
                    } else {
                        $this->removeActiveBothDirections((int) $sourceId);
                    }
                }
            }
        }, 3);
    }

    public function dismiss(ItemMatch $match): void
    {
        DB::transaction(function () use ($match): void {
            Item::withTrashed()->whereKey($match->source_item_id)->lockForUpdate()->firstOrFail();
            $current = ItemMatch::query()->whereKey($match->getKey())
                ->where('source_item_id', $match->source_item_id)->lockForUpdate()->firstOrFail();

            if ($current->dismissed_at === null) {
                $current->forceFill(['dismissed_at' => now()])->save();
            }

            $match->dismissed_at = $current->dismissed_at;
        }, 3);
    }

    private function candidateQuery(Item $source): Builder
    {
        $query = Item::query()->active();
        $type = ItemType::tryFrom($this->enumValue($source->type));
        $date = $this->eventDate($source);

        if ($type === null || $date === null || $source->category_id === null) {
            return $query->whereRaw('1 = 0');
        }

        $before = (int) $this->settings['date_window']['found_before_lost_days'];
        $after = $this->windowDays($source);
        $minimum = $type === ItemType::Lost ? $date->subDays($before) : $date->subDays($after);
        $maximum = $type === ItemType::Lost ? $date->addDays($after) : $date->addDays($before);

        return $query->where('type', $type->opposite()->value)
            ->where('category_id', $source->category_id)->whereKeyNot($source->getKey())
            ->whereBetween('event_date', [$minimum->toDateString(), $maximum->toDateString()]);
    }

    private function removeActiveBothDirections(int $itemId): void
    {
        ItemMatch::query()->whereNull('dismissed_at')->where(function (Builder $query) use ($itemId): void {
            $query->where('source_item_id', $itemId)->orWhere('candidate_item_id', $itemId);
        })->delete();
    }

    /** @param list<int> $orderedCandidateIds */
    private function activeMatches(Item $source, array $orderedCandidateIds): Collection
    {
        if ($orderedCandidateIds === []) {
            return new Collection;
        }

        $matches = ItemMatch::query()->where('source_item_id', $source->getKey())->whereNull('dismissed_at')
            ->whereIn('candidate_item_id', $orderedCandidateIds)
            ->whereHas('sourceItem', fn (Builder $query): Builder => $query->active())
            ->whereHas('candidateItem', fn (Builder $query): Builder => $query->active())
            ->with(['candidateItem.category', 'candidateItem.district', 'candidateItem.metroStation', 'candidateItem.photos'])
            ->get()->keyBy('candidate_item_id');
        $ordered = [];

        foreach ($orderedCandidateIds as $candidateId) {
            if ($match = $matches->get($candidateId)) {
                $ordered[] = $match;
            }
        }

        return new Collection($ordered);
    }

    private function isPublished(Item $item): bool
    {
        return $this->enumValue($item->status) === ItemStatus::Published->value && $item->deleted_at === null;
    }

    private function enumValue(mixed $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (string) $value;
    }

    private function eventDate(Item $item): ?CarbonImmutable
    {
        if ($item->event_date === null) {
            return null;
        }

        $value = $item->event_date instanceof DateTimeInterface
            ? $item->event_date->format('Y-m-d') : (string) $item->event_date;

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');

            return $date && $date->format('Y-m-d') === $value ? $date : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function windowDays(Item $item): int
    {
        $slug = $item->category?->slug;

        return (int) (in_array($slug, $this->settings['date_window']['extended_category_slugs'], true)
            ? $this->settings['date_window']['extended_found_after_lost_days']
            : $this->settings['date_window']['found_after_lost_days']);
    }

    private function level(float $score): string
    {
        return $score >= $this->settings['thresholds']['high'] ? 'high'
            : ($score >= $this->settings['thresholds']['medium'] ? 'medium' : 'possible');
    }

    /** @return array{0: float, 1: string, 2: array} */
    private function placeScore(Item $source, Item $candidate): array
    {
        if ($source->metro_station_id !== null && $candidate->metro_station_id !== null
            && (string) $source->metro_station_id === (string) $candidate->metro_station_id) {
            return [(float) $this->settings['place_scores']['metro_station'], 'Совпадает станция метро', [
                'basis' => 'metro_station', 'metro_station_id' => (int) $source->metro_station_id,
            ]];
        }

        if ($source->district_id !== null && $candidate->district_id !== null
            && (string) $source->district_id === (string) $candidate->district_id) {
            return [(float) $this->settings['place_scores']['district'], 'Совпадает район', [
                'basis' => 'district', 'district_id' => (int) $source->district_id,
            ]];
        }

        $common = $this->intersection(
            $this->normalizer->tokens($source->location_text),
            $this->normalizer->tokens($candidate->location_text),
        );

        if ($common !== []) {
            return [(float) $this->settings['place_scores']['location_text'], 'Совпадает описание места', [
                'basis' => 'location_text', 'common_tokens' => $common,
            ]];
        }

        return [0.0, '', []];
    }

    private function keywordTokens(Item $item): array
    {
        return $this->normalizer->tokens(implode(' ', [
            (string) $item->title, (string) $item->description, (string) $item->distinctive_features,
        ]));
    }

    private function featureTokens(Item $item): array
    {
        return array_values(array_filter(
            $this->normalizer->tokens($item->distinctive_features),
            fn (string $token): bool => mb_strlen($token, 'UTF-8') >= $this->settings['features']['min_token_length']
                && ! isset($this->commonFeatureWords[$token]),
        ));
    }

    private function intersection(array $left, array $right): array
    {
        $common = array_values(array_intersect($left, $right));
        sort($common, SORT_STRING);

        return $common;
    }

    private function addReason(array &$reasons, string $feature, string $label, float $points, array $detail): void
    {
        if ($points > 0) {
            $reasons[] = ['feature' => $feature, 'label' => $label, 'points' => $points, 'detail' => $detail];
        }
    }

    private function publishedAt(Item $item): string
    {
        return $item->published_at?->format('Y-m-d H:i:s.u') ?? '';
    }

    /** Visibility, ownership, contact, photos and service timestamps do not affect dismissal. */
    private function fingerprint(Item $source, Item $candidate): string
    {
        $input = fn (Item $item): array => [
            'type' => $this->enumValue($item->type),
            'category_id' => (int) $item->category_id,
            'window_days' => $this->windowDays($item),
            'event_date' => $this->eventDate($item)?->toDateString(),
            'metro_station_id' => $item->metro_station_id === null ? null : (int) $item->metro_station_id,
            'district_id' => $item->district_id === null ? null : (int) $item->district_id,
            'location_tokens' => $this->normalizer->tokens($item->location_text),
            'keyword_tokens' => $this->keywordTokens($item),
            'color' => $this->normalizer->normalize((string) $item->color),
            'brand' => $this->normalizer->normalize((string) $item->brand),
            'feature_tokens' => $this->featureTokens($item),
        ];
        $formula = array_intersect_key($this->settings, array_flip([
            'version', 'weights', 'thresholds', 'date_bands', 'place_scores', 'color_scores',
            'brand_scores', 'brand_substring_min_length', 'color_synonyms', 'features',
        ]));

        return hash('sha256', json_encode(
            $this->canonicalize(['formula' => $formula, 'source' => $input($source), 'candidate' => $input($candidate)]),
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
    }

    private function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = $this->canonicalize($child);
            }
        }

        return $value;
    }
}
