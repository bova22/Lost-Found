<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\Role;
use App\Models\Category;
use App\Models\District;
use App\Models\Item;
use App\Models\ItemMatch;
use App\Models\MetroStation;
use App\Models\User;
use App\Services\MatchService;
use App\Services\TextNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MatchingTest extends TestCase
{
    use RefreshDatabase;

    private MatchService $matcher;

    private Category $category;

    private District $lostDistrict;

    private District $foundDistrict;

    private User $owner;

    private User $other;

    protected function beforeRefreshingDatabase(): void
    {
        // Never let this feature suite migrate or touch a developer/MySQL database.
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = app(MatchService::class);
        $this->category = Category::factory()->create(['slug' => 'other']);
        $this->lostDistrict = District::factory()->create();
        $this->foundDistrict = District::factory()->create();
        $this->owner = User::factory()->create();
        $this->other = User::factory()->create();
    }

    public function test_recalculation_persists_explanations_and_is_idempotent(): void
    {
        [$source, $candidate] = $this->pair();
        $first = $this->matcher->recalculate($source)->sole();
        $id = $first->id;
        $createdAt = $first->created_at->toISOString();
        $expected = $this->matcher->score($source->load('category'), $candidate->load('category'));

        self::assertSame('50.00', $first->score);
        self::assertSame('possible', $first->level);
        self::assertEquals($expected['reasons'], $first->reasons_json);
        self::assertEquals($expected['breakdown'], $first->breakdown);
        self::assertSame(0, $first->date_difference);
        self::assertSame('1.0.0', $first->algorithm_version);
        self::assertNotNull($first->calculated_at);
        self::assertSame(64, strlen($first->matching_fingerprint));

        for ($iteration = 0; $iteration < 3; $iteration++) {
            $again = $this->matcher->recalculate($source)->sole();
            self::assertSame($id, $again->id);
            self::assertSame($createdAt, $again->created_at->toISOString());
            self::assertSame($first->reasons_json, $again->reasons_json);
            self::assertSame($first->matching_fingerprint, $again->matching_fingerprint);
        }

        $this->assertDatabaseCount('matches', 1);
        $this->matcher->refreshAffected($candidate);
        $this->matcher->refreshAffected($candidate);
        $this->assertDatabaseCount('matches', 2);
        $this->assertDirectedPair($source, $candidate);
        $this->assertDirectedPair($candidate, $source);
    }

    public function test_only_scores_at_least_45_are_stored(): void
    {
        $source = $this->item(['brand' => 'Canon']);
        $at45 = $this->item(['type' => ItemType::Found, 'event_date' => '2025-01-22'], $this->other);
        $at44 = $this->item([
            'type' => ItemType::Found, 'event_date' => '2025-01-24', 'brand' => 'Canon Camera',
        ], $this->other);
        $matches = $this->matcher->recalculate($source);

        self::assertSame([$at45->id], $matches->pluck('candidate_item_id')->all());
        self::assertSame('45.00', $matches->sole()->score);
        self::assertSame('possible', $matches->sole()->level);
        $this->assertDatabaseMissing('matches', ['source_item_id' => $source->id, 'candidate_item_id' => $at44->id]);
    }

    #[DataProvider('directedDateWindows')]
    public function test_candidate_query_respects_physical_and_inverse_window_boundaries(
        string $sourceType,
        string $slug,
        int $candidateMinusSource,
        bool $eligible,
    ): void {
        $category = $slug === 'other' ? $this->category : Category::factory()->create(['slug' => $slug]);
        $type = ItemType::from($sourceType);
        $source = $this->item(['type' => $type, 'category_id' => $category->id, 'title' => 'Жетон']);
        $candidate = $this->item([
            'type' => $type->opposite(), 'category_id' => $category->id, 'title' => 'Жетон',
            'event_date' => CarbonImmutable::parse('2025-01-20', 'UTC')->addDays($candidateMinusSource)->toDateString(),
        ], $this->other);
        $direct = $this->matcher->recalculate($source);
        $inverse = $this->matcher->recalculate($candidate);

        self::assertCount($eligible ? 1 : 0, $direct);
        self::assertCount($eligible ? 1 : 0, $inverse);
        self::assertSame($eligible, $this->matcher->score($source->load('category'), $candidate->load('category'))['eligible']);

        if ($eligible) {
            self::assertSame($direct->sole()->score, $inverse->sole()->score);
            self::assertSame($direct->sole()->reasons_json, $inverse->sole()->reasons_json);
            self::assertSame(abs($candidateMinusSource), $direct->sole()->date_difference);

            if (abs($candidateMinusSource) > 30) {
                self::assertEquals(0, $direct->sole()->breakdown['date']);
                self::assertNotContains('date', array_column($direct->sole()->reasons_json, 'feature'));
                self::assertSame('45.00', $direct->sole()->score);
            }
        }
    }

    public static function directedDateWindows(): array
    {
        return [
            'lost ordinary -8 excluded' => ['lost', 'other', -8, false],
            'lost ordinary -7 included' => ['lost', 'other', -7, true],
            'lost ordinary +30 included' => ['lost', 'other', 30, true],
            'lost ordinary +31 excluded' => ['lost', 'other', 31, false],
            'found ordinary inverse -31 excluded' => ['found', 'other', -31, false],
            'found ordinary inverse -30 included' => ['found', 'other', -30, true],
            'found ordinary inverse +7 included' => ['found', 'other', 7, true],
            'found ordinary inverse +8 excluded' => ['found', 'other', 8, false],
            'lost documents +60 included date0' => ['lost', 'documents', 60, true],
            'lost documents +61 excluded' => ['lost', 'documents', 61, false],
            'lost documents -8 not extended' => ['lost', 'documents', -8, false],
            'found documents inverse -60 included date0' => ['found', 'documents', -60, true],
            'found documents inverse -61 excluded' => ['found', 'documents', -61, false],
            'found documents inverse +8 not extended' => ['found', 'documents', 8, false],
            'lost keys +60 included date0' => ['lost', 'keys', 60, true],
            'found keys inverse -60 included date0' => ['found', 'keys', -60, true],
        ];
    }

    public function test_freshest_200_candidates_are_bounded_before_scoring_and_only_twenty_remain_active(): void
    {
        $source = $this->item(['color' => 'черный', 'brand' => 'Canon']);
        $oldBest = $this->item([
            'type' => ItemType::Found, 'color' => 'черный', 'brand' => 'Canon',
            'published_at' => '2025-02-01 10:00:00',
        ], $this->other);
        self::assertSame('65.00', $this->matcher->recalculate($source)->sole()->score);
        $fresh = Item::factory()->count(200)->create($this->attributes([
            'type' => ItemType::Found, 'event_date' => '2025-01-22', 'published_at' => '2025-02-02 12:00:00',
        ], $this->other));
        $matches = $this->matcher->recalculate($source);

        self::assertCount(20, $matches);
        self::assertSame($fresh->sortByDesc('id')->take(20)->pluck('id')->all(), $matches->pluck('candidate_item_id')->all());
        self::assertNotContains($oldBest->id, $matches->pluck('candidate_item_id')->all());
        $this->assertDatabaseMissing('matches', ['source_item_id' => $source->id, 'candidate_item_id' => $oldBest->id]);
        self::assertSame(20, ItemMatch::query()->where('source_item_id', $source->id)->whereNull('dismissed_at')->count());
        self::assertSame(['45.00'], $matches->pluck('score')->unique()->values()->all());
    }

    public function test_order_is_score_then_absolute_date_then_publication_then_candidate_id(): void
    {
        $source = $this->item(['color' => 'черный']);
        $high = $this->item(['type' => ItemType::Found, 'color' => 'черный', 'published_at' => '2025-02-01 08:00:00'], $this->other);
        $older = $this->item(['type' => ItemType::Found, 'published_at' => '2025-02-01 09:00:00'], $this->other);
        $newer = $this->item(['type' => ItemType::Found, 'published_at' => '2025-02-02 12:00:00'], $this->other);
        $sameTimeHigherId = $this->item(['type' => ItemType::Found, 'published_at' => '2025-02-02 12:00:00'], $this->other);
        $dateOne = $this->item([
            'type' => ItemType::Found, 'event_date' => '2025-01-21', 'published_at' => '2025-02-03 12:00:00',
        ], $this->other);
        $expectedIds = [$high->id, $sameTimeHigherId->id, $newer->id, $older->id, $dateOne->id];
        self::assertSame($expectedIds, $this->matcher->recalculate($source)->pluck('candidate_item_id')->all());
        Sanctum::actingAs($this->owner);
        self::assertSame($expectedIds, array_column($this->getJson("/api/items/{$source->id}/matches")->assertOk()->json('data'), 'candidate_item_id'));
    }

    public function test_dismissal_is_directed_idempotent_and_does_not_consume_an_active_slot(): void
    {
        $source = $this->item();
        Item::factory()->count(21)->create($this->attributes(['type' => ItemType::Found], $this->other));
        $first = $this->matcher->recalculate($source)->first();
        $this->matcher->dismiss($first);
        $dismissedAt = $first->fresh()->dismissed_at->toISOString();
        $this->travel(10)->seconds();
        $this->matcher->dismiss($first);
        $matches = $this->matcher->recalculate($source);

        self::assertCount(20, $matches);
        self::assertNotContains($first->candidate_item_id, $matches->pluck('candidate_item_id')->all());
        self::assertSame($dismissedAt, $first->fresh()->dismissed_at->toISOString());
        self::assertSame(21, ItemMatch::query()->where('source_item_id', $source->id)->count());
        $inverse = $this->matcher->recalculate(Item::findOrFail($first->candidate_item_id))->sole();
        self::assertNull($inverse->dismissed_at);
        self::assertSame($source->id, $inverse->candidate_item_id);
    }

    public function test_normalized_unchanged_pair_preserves_dismissal_after_unscored_metadata_changes(): void
    {
        [$source, $candidate] = $this->pair(['brand' => 'Canon'], ['brand' => 'canon']);
        $match = $this->matcher->recalculate($source)->sole();
        $fingerprint = $match->matching_fingerprint;
        $this->matcher->dismiss($match);
        $candidate->forceFill([
            'brand' => '  CANON!!! ', 'contact_method' => 'phone', 'event_time_from' => '09:00:00',
            'event_time_to' => '11:00:00', 'latitude' => 53.9, 'longitude' => 27.56,
            'published_at' => '2025-02-03 12:00:00',
        ])->save();
        $this->matcher->refreshAffected($candidate);

        self::assertCount(0, $this->matcher->recalculate($source));
        self::assertNotNull($match->fresh()->dismissed_at);
        self::assertSame($fingerprint, $match->fresh()->matching_fingerprint);
        self::assertSame('57.00', $match->fresh()->score);
    }

    #[DataProvider('changedSide')]
    public function test_real_score_input_change_can_clear_dismissal_on_either_side(string $side): void
    {
        [$source, $candidate] = $this->pair(
            ['brand' => 'Canon', 'color' => $side === 'source' ? null : 'черный'],
            ['brand' => 'Canon', 'color' => $side === 'candidate' ? null : 'черный'],
        );
        $match = $this->matcher->recalculate($source)->sole();
        $fingerprint = $match->matching_fingerprint;
        $this->matcher->dismiss($match);
        $changed = $side === 'source' ? $source : $candidate;
        $changed->forceFill(['color' => 'черный'])->save();
        $this->matcher->refreshAffected($changed);
        $again = $this->matcher->recalculate($source)->sole();

        self::assertSame($match->id, $again->id);
        self::assertNull($again->dismissed_at);
        self::assertNotSame($fingerprint, $again->matching_fingerprint);
        self::assertSame('65.00', $again->score);
    }

    public static function changedSide(): array
    {
        return ['source input changed' => ['source'], 'candidate input changed' => ['candidate']];
    }

    public function test_algorithm_version_change_can_clear_dismissal(): void
    {
        [$source] = $this->pair();
        $match = $this->matcher->recalculate($source)->sole();
        $this->matcher->dismiss($match);
        $settings = config('matching');
        $settings['version'] = '1.0.1';
        $nextVersion = new MatchService(new TextNormalizer($settings), $settings);
        $again = $nextVersion->recalculate($source)->sole();

        self::assertSame($match->id, $again->id);
        self::assertNull($again->dismissed_at);
        self::assertSame('1.0.1', $again->algorithm_version);
        self::assertNotSame($match->matching_fingerprint, $again->matching_fingerprint);
    }

    public function test_legacy_nullable_fingerprint_is_initialized_without_resurrecting_dismissal(): void
    {
        [$source] = $this->pair();
        $match = $this->matcher->recalculate($source)->sole();
        $this->matcher->dismiss($match);
        $match->forceFill(['matching_fingerprint' => null])->save();

        self::assertCount(0, $this->matcher->recalculate($source));
        self::assertNotNull($match->fresh()->dismissed_at);
        self::assertSame(64, strlen($match->fresh()->matching_fingerprint));
    }

    public function test_recalculation_replaces_stale_active_reasons_and_breakdown(): void
    {
        $station = MetroStation::factory()->create();
        [$source, $candidate] = $this->pair(
            ['title' => 'жетон кошелек', 'brand' => 'Canon', 'color' => 'черный', 'metro_station_id' => $station->id],
            ['title' => 'жетон паспорт', 'brand' => 'Canon', 'color' => 'черный', 'metro_station_id' => $station->id],
        );
        $old = $this->matcher->recalculate($source)->sole();
        self::assertSame('85.00', $old->score);
        $candidate->forceFill(['title' => 'другое', 'brand' => null, 'color' => null, 'metro_station_id' => null])->save();
        $this->matcher->refreshAffected($candidate);
        $again = $this->matcher->recalculate($source)->sole();

        self::assertSame($old->id, $again->id);
        self::assertSame('50.00', $again->score);
        self::assertSame(['category', 'date'], array_column($again->reasons_json, 'feature'));
        self::assertEquals(['category' => 30, 'date' => 20, 'place' => 0, 'keywords' => 0, 'color' => 0, 'brand' => 0, 'features' => 0], $again->breakdown);
    }

    public function test_category_edit_refreshes_self_old_incoming_and_newly_eligible_sources(): void
    {
        [$oldSource, $changed] = $this->pair();
        $keys = Category::factory()->create(['slug' => 'keys']);
        $newSource = $this->item(['category_id' => $keys->id]);
        $this->matcher->refreshAffected($changed);
        $this->assertDirectedPair($oldSource, $changed);
        $changed->forceFill(['category_id' => $keys->id])->save();
        $this->matcher->refreshAffected($changed);

        $this->assertDatabaseMissing('matches', ['source_item_id' => $oldSource->id, 'candidate_item_id' => $changed->id]);
        $this->assertDatabaseMissing('matches', ['source_item_id' => $changed->id, 'candidate_item_id' => $oldSource->id]);
        $this->assertDirectedPair($newSource, $changed);
        $this->assertDirectedPair($changed, $newSource);
        $this->assertDatabaseCount('matches', 2);
    }

    public function test_date_edit_refreshes_old_and_new_incoming_sources(): void
    {
        [$oldSource, $changed] = $this->pair();
        $newSource = $this->item(['event_date' => '2025-03-01']);
        $this->matcher->refreshAffected($changed);
        $changed->forceFill(['event_date' => '2025-03-01'])->save();
        $this->matcher->refreshAffected($changed);

        $this->assertDatabaseMissing('matches', ['source_item_id' => $oldSource->id, 'candidate_item_id' => $changed->id]);
        $this->assertDatabaseMissing('matches', ['source_item_id' => $changed->id, 'candidate_item_id' => $oldSource->id]);
        $this->assertDirectedPair($newSource, $changed);
        $this->assertDirectedPair($changed, $newSource);
    }

    public function test_type_edit_refreshes_old_and_new_incoming_without_deleting_unrelated_pairs(): void
    {
        [$oldSource, $changed] = $this->pair();
        $newSource = $this->item(['type' => ItemType::Found], $this->other);
        $this->matcher->refreshAffected($changed);
        $changed->forceFill(['type' => ItemType::Lost])->save();
        $this->matcher->refreshAffected($changed);

        $this->assertDatabaseMissing('matches', ['source_item_id' => $oldSource->id, 'candidate_item_id' => $changed->id]);
        $this->assertDatabaseMissing('matches', ['source_item_id' => $changed->id, 'candidate_item_id' => $oldSource->id]);
        $this->assertDirectedPair($newSource, $changed);
        $this->assertDirectedPair($changed, $newSource);
        $this->assertDirectedPair($oldSource, $newSource);
    }

    #[DataProvider('inactiveTransitions')]
    public function test_close_hide_draft_and_soft_delete_remove_active_matches_in_both_directions(string $transition): void
    {
        [$source, $changed] = $this->pair();
        $this->matcher->refreshAffected($changed);
        $this->assertDatabaseCount('matches', 2);
        $this->makeInactive($changed, $transition);
        $this->matcher->refreshAffected($changed);

        $this->assertDatabaseCount('matches', 0);
        self::assertCount(0, $this->matcher->recalculate($source));
        self::assertCount(0, $this->matcher->recalculate($changed));
    }

    #[DataProvider('inactiveTransitions')]
    public function test_inactive_parents_keep_dismissed_tombstones_but_never_expose_them(string $transition): void
    {
        [$source, $changed] = $this->pair();
        $this->matcher->refreshAffected($changed);
        $dismissed = ItemMatch::query()->where('source_item_id', $source->id)->sole();
        $this->matcher->dismiss($dismissed);
        $fingerprint = $dismissed->matching_fingerprint;
        $this->makeInactive($changed, $transition);
        $this->matcher->refreshAffected($changed);

        $this->assertDatabaseCount('matches', 1);
        self::assertNotNull($dismissed->fresh()->dismissed_at);
        self::assertSame($fingerprint, $dismissed->fresh()->matching_fingerprint);
        self::assertCount(0, $this->matcher->recalculate($source));
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/items/{$source->id}/matches")->assertOk()->assertExactJson(['data' => []]);
    }

    public static function inactiveTransitions(): array
    {
        return ['close' => ['closed'], 'hide' => ['hidden'], 'draft' => ['draft'], 'soft delete' => ['deleted']];
    }

    public function test_hide_then_restore_unchanged_does_not_resurrect_dismissed_pair(): void
    {
        [$source, $changed] = $this->pair();
        $this->matcher->refreshAffected($changed);
        $dismissed = ItemMatch::query()->where('source_item_id', $source->id)->sole();
        $this->matcher->dismiss($dismissed);
        $changed->forceFill(['status' => ItemStatus::Hidden])->save();
        $this->matcher->refreshAffected($changed);
        $changed->forceFill(['status' => ItemStatus::Published, 'published_at' => '2025-02-05 12:00:00'])->save();
        $this->matcher->refreshAffected($changed);

        self::assertCount(0, $this->matcher->recalculate($source));
        self::assertNotNull($dismissed->fresh()->dismissed_at);
        self::assertCount(1, $this->matcher->recalculate($changed));
        $this->assertDatabaseCount('matches', 2);
    }

    public function test_inactive_source_keeps_tombstone_but_cleans_reverse_active_pair(): void
    {
        [$changed, $candidate] = $this->pair();
        $this->matcher->refreshAffected($changed);
        $dismissed = ItemMatch::query()->where('source_item_id', $changed->id)->sole();
        $this->matcher->dismiss($dismissed);
        $changed->forceFill(['status' => ItemStatus::Hidden])->save();
        $this->matcher->refreshAffected($changed);

        self::assertCount(0, $this->matcher->recalculate($changed));
        self::assertCount(0, $this->matcher->recalculate($candidate));
        self::assertNotNull($dismissed->fresh()->dismissed_at);
        $this->assertDatabaseCount('matches', 1);
    }

    public function test_old_incoming_source_is_recalculated_to_fill_a_freed_twentieth_slot(): void
    {
        $source = $this->item();
        $candidates = Item::factory()->count(21)->create($this->attributes(['type' => ItemType::Found], $this->other));
        $oldest = $candidates->first();
        $this->matcher->refreshAffected($source);
        self::assertNotContains($oldest->id, $this->matcher->recalculate($source)->pluck('candidate_item_id')->all());
        $changed = $candidates->last();
        $changed->forceFill(['status' => ItemStatus::Hidden])->save();
        $this->matcher->refreshAffected($changed);
        $matches = $this->matcher->recalculate($source);

        self::assertCount(20, $matches);
        self::assertContains($oldest->id, $matches->pluck('candidate_item_id')->all());
        self::assertNotContains($changed->id, $matches->pluck('candidate_item_id')->all());
        $this->assertDatabaseMissing('matches', ['source_item_id' => $changed->id]);
        $this->assertDatabaseMissing('matches', ['candidate_item_id' => $changed->id]);
    }

    public function test_new_affected_source_discovery_is_bounded_to_the_freshest_200(): void
    {
        $changed = $this->item(['type' => ItemType::Found], $this->other);
        $sources = Item::factory()->count(201)->create($this->attributes(['published_at' => '2025-02-02 12:00:00']));
        $oldest = $sources->first();
        $this->matcher->refreshAffected($changed);

        self::assertSame(200, ItemMatch::query()->where('candidate_item_id', $changed->id)->whereNull('dismissed_at')->count());
        self::assertSame(20, ItemMatch::query()->where('source_item_id', $changed->id)->whereNull('dismissed_at')->count());
        $this->assertDatabaseMissing('matches', ['source_item_id' => $oldest->id, 'candidate_item_id' => $changed->id]);
    }

    public function test_all_old_incoming_sources_are_processed_even_outside_the_new_200_bound(): void
    {
        $changed = $this->item(['type' => ItemType::Found], $this->other);
        $sources = Item::factory()->count(201)->create($this->attributes());
        $rows = [];

        foreach ($sources as $source) {
            $rows[] = [
                'source_item_id' => $source->id, 'candidate_item_id' => $changed->id,
                'score' => 50, 'level' => 'possible', 'reasons_json' => '[]',
                'breakdown' => '{"category":30,"date":20,"place":0,"keywords":0,"color":0,"brand":0,"features":0}',
                'date_difference' => 0, 'algorithm_version' => '1.0.0', 'matching_fingerprint' => null,
                'calculated_at' => '2025-02-01 12:00:00', 'created_at' => '2025-02-01 12:00:00', 'updated_at' => '2025-02-01 12:00:00',
            ];
        }

        foreach (array_chunk($rows, 50) as $chunk) {
            ItemMatch::query()->insert($chunk);
        }

        $changed->forceFill(['event_date' => '2025-01-21'])->save();
        $this->matcher->refreshAffected($changed);
        self::assertSame(201, ItemMatch::query()->where('candidate_item_id', $changed->id)->where('date_difference', 1)->count());
        $oldestPair = ItemMatch::query()->where('source_item_id', $sources->first()->id)->where('candidate_item_id', $changed->id)->sole();
        self::assertSame(['category', 'date'], array_column($oldestPair->reasons_json, 'feature'));
    }

    public function test_nested_transaction_rollback_is_atomic_and_no_job_is_dispatched(): void
    {
        Queue::fake();
        [$source, $changed] = $this->pair(['color' => 'черный']);
        $this->matcher->refreshAffected($changed);
        $before = ItemMatch::query()->where('source_item_id', $source->id)->sole();
        $transactionLevel = DB::transactionLevel();

        try {
            DB::transaction(function () use ($changed, $source): void {
                $changed->forceFill(['color' => 'черный'])->save();
                $this->matcher->refreshAffected($changed);
                self::assertSame('58.00', ItemMatch::query()->where('source_item_id', $source->id)->sole()->score);
                throw new RuntimeException('Intentional isolated transaction rollback');
            });
            self::fail('The isolated transaction should roll back');
        } catch (RuntimeException $exception) {
            self::assertSame('Intentional isolated transaction rollback', $exception->getMessage());
        }

        self::assertSame($transactionLevel, DB::transactionLevel());
        self::assertNull($changed->fresh()->color);
        self::assertSame('50.00', $before->fresh()->score);
        self::assertSame($before->matching_fingerprint, $before->fresh()->matching_fingerprint);
        $this->assertDatabaseCount('matches', 2);
        Queue::assertNothingPushed();
    }

    public function test_api_matches_require_authentication_and_source_ownership_even_for_admin(): void
    {
        [$source] = $this->pair();
        $match = $this->matcher->recalculate($source)->sole();
        $this->getJson("/api/items/{$source->id}/matches")->assertUnauthorized();
        $this->deleteJson("/api/items/{$source->id}/matches/{$match->id}")->assertUnauthorized();
        Sanctum::actingAs($this->other);
        $this->getJson("/api/items/{$source->id}/matches")->assertForbidden();
        $this->deleteJson("/api/items/{$source->id}/matches/{$match->id}")->assertForbidden();
        $admin = User::factory()->create(['role' => Role::Admin]);
        Sanctum::actingAs($admin);
        $this->getJson("/api/items/{$source->id}/matches")->assertForbidden();
        $this->deleteJson("/api/items/{$source->id}/matches/{$match->id}")->assertForbidden();
        self::assertNull($match->fresh()->dismissed_at);
    }

    public function test_api_owner_receives_explanations_but_never_contacts_or_matching_fingerprint(): void
    {
        [$source, $candidate] = $this->pair();
        Sanctum::actingAs($this->owner);
        $response = $this->getJson("/api/items/{$source->id}/matches")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.source_item_id', $source->id)
            ->assertJsonPath('data.0.candidate_item_id', $candidate->id)
            ->assertJsonPath('data.0.score', 50)
            ->assertJsonPath('data.0.level', 'possible')
            ->assertJsonPath('data.0.algorithm_version', '1.0.0')
            ->assertJsonPath('data.0.date_difference', 0)
            ->assertJsonPath('data.0.candidate_item.id', $candidate->id);
        $data = $response->json('data.0');
        self::assertSame(['category', 'date'], array_column($data['reasons'], 'feature'));
        self::assertEquals(30, $data['breakdown']['category']);
        self::assertArrayNotHasKey('matching_fingerprint', $data);
        self::assertArrayNotHasKey('dismissed_at', $data);

        foreach (['email', 'phone', 'telegram', 'latitude', 'longitude', 'user_id', 'path'] as $secret) {
            self::assertArrayNotHasKey($secret, $data['candidate_item']);
        }
    }

    public function test_api_owner_dismisses_with_empty_204_and_repeat_does_not_resurrect(): void
    {
        [$source] = $this->pair();
        $match = $this->matcher->recalculate($source)->sole();
        Sanctum::actingAs($this->owner);
        $this->deleteJson("/api/items/{$source->id}/matches/{$match->id}")->assertNoContent();
        $dismissedAt = $match->fresh()->dismissed_at->toISOString();
        $this->deleteJson("/api/items/{$source->id}/matches/{$match->id}")->assertNoContent();
        $this->getJson("/api/items/{$source->id}/matches")->assertOk()->assertExactJson(['data' => []]);
        self::assertSame($dismissedAt, $match->fresh()->dismissed_at->toISOString());
    }

    public function test_api_match_id_must_belong_to_the_route_source_item(): void
    {
        [$source] = $this->pair();
        $otherSource = $this->item();
        $unrelatedMatch = $this->matcher->recalculate($otherSource)->sole();
        Sanctum::actingAs($this->owner);
        $this->deleteJson("/api/items/{$source->id}/matches/{$unrelatedMatch->id}")->assertNotFound();
        self::assertNull($unrelatedMatch->fresh()->dismissed_at);
    }

    public function test_api_closed_owner_source_is_empty_and_soft_deleted_source_is_404(): void
    {
        [$source] = $this->pair();
        $this->matcher->refreshAffected($source);
        $source->forceFill(['status' => ItemStatus::Closed, 'closed_at' => now(), 'resolution' => 'returned'])->save();
        $this->matcher->refreshAffected($source);
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/items/{$source->id}/matches")->assertOk()->assertExactJson(['data' => []]);
        $source->delete();
        $this->matcher->refreshAffected($source);
        $this->getJson("/api/items/{$source->id}/matches")->assertNotFound();
    }

    private function item(array $overrides = [], ?User $user = null): Item
    {
        return Item::factory()->create($this->attributes($overrides, $user));
    }

    /** Test-only deterministic input: real required fields, no accidental text/place score. */
    private function attributes(array $overrides = [], ?User $user = null): array
    {
        $type = $overrides['type'] ?? ItemType::Lost;
        $isLost = ($type instanceof ItemType ? $type : ItemType::from($type)) === ItemType::Lost;

        return array_replace([
            'user_id' => ($user ?? $this->owner)->id, 'category_id' => $this->category->id,
            'district_id' => $isLost ? $this->lostDistrict->id : $this->foundDistrict->id,
            'metro_station_id' => null, 'type' => $type, 'status' => ItemStatus::Published,
            'title' => 'Это', 'description' => 'Это', 'brand' => null, 'color' => null,
            'distinctive_features' => null, 'location_text' => 'на', 'event_date' => '2025-01-20',
            'event_time_from' => null, 'event_time_to' => null, 'latitude' => null, 'longitude' => null,
            'contact_method' => 'email', 'published_at' => '2025-02-01 12:00:00',
            'closed_at' => null, 'resolution' => null,
        ], $overrides);
    }

    private function pair(array $sourceOverrides = [], array $candidateOverrides = []): array
    {
        return [
            $this->item(array_replace(['type' => ItemType::Lost], $sourceOverrides)),
            $this->item(array_replace(['type' => ItemType::Found], $candidateOverrides), $this->other),
        ];
    }

    private function assertDirectedPair(Item $source, Item $candidate): void
    {
        $this->assertDatabaseHas('matches', [
            'source_item_id' => $source->id, 'candidate_item_id' => $candidate->id, 'dismissed_at' => null,
        ]);
    }

    private function makeInactive(Item $item, string $transition): void
    {
        if ($transition === 'deleted') {
            $item->delete();
        } else {
            $item->forceFill(['status' => ItemStatus::from($transition)])->save();
        }
    }
}
