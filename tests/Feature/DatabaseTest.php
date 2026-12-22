<?php

namespace Tests\Feature;

use App\Enums\ContactMethod;
use App\Enums\ItemResolution;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Enums\ResponseStatus;
use App\Enums\Role;
use App\Models\Category;
use App\Models\District;
use App\Models\Favorite;
use App\Models\Item;
use App\Models\ItemMatch;
use App\Models\ItemPhoto;
use App\Models\ItemResponse;
use App\Models\MetroStation;
use App\Models\ModerationLog;
use App\Models\Report;
use App\Models\User;
use App\Policies\ItemPolicy;
use App\Policies\ItemResponsePolicy;
use App\Policies\ReportPolicy;
use App\Services\MatchService;
use Carbon\CarbonImmutable;
use Database\Factories\Support\WebpFixture;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DatabaseTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        // Refuse to run migration commands against a real/local/MySQL database.
        $this->assertTrue($this->app->environment('testing'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Other teammates may run PHP processes simultaneously: never clean their fake disk.
        $disk = Storage::fake('database-test-'.getmypid(), ['throw' => true]);
        Storage::set('item_photos', $disk);
    }

    public function test_schema_contains_every_domain_and_standard_laravel_sanctum_table(): void
    {
        foreach ([
            'users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks',
            'jobs', 'job_batches', 'failed_jobs', 'personal_access_tokens',
            'categories', 'districts', 'metro_stations', 'items', 'item_photos',
            'matches', 'responses', 'favorites', 'reports', 'moderation_logs',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertTrue(Schema::hasColumns('users', ['role', 'phone', 'telegram', 'preferred_contact']));
        $this->assertTrue(Schema::hasColumns('items', ['event_date', 'event_time_from', 'event_time_to', 'latitude', 'longitude', 'published_at', 'resolution', 'closed_at', 'deleted_at']));
        $this->assertTrue(Schema::hasColumns('item_photos', ['disk', 'path', 'mime_type', 'size_bytes', 'width', 'height', 'sort_order', 'is_cover']));
        $this->assertTrue(Schema::hasColumns('matches', ['reasons_json', 'breakdown', 'date_difference', 'matching_fingerprint', 'algorithm_version', 'calculated_at', 'dismissed_at']));
        $this->assertTrue(Schema::hasColumns('reports', ['open_marker', 'moderator_id', 'moderator_note', 'resolved_at']));
        $this->assertTrue(Schema::hasColumns('responses', ['active_marker', 'created_at', 'updated_at']));
        $this->assertTrue(Schema::hasColumns('moderation_logs', ['details_json', 'created_at']));
        foreach (['time_from', 'time_to'] as $alias) {
            $this->assertFalse(Schema::hasColumn('items', $alias));
        }
        $this->assertFalse(Schema::hasColumn('moderation_logs', 'updated_at'));
        $this->assertFalse(Schema::hasColumn('users', 'telegram_username'));
        $this->assertFalse(Schema::hasColumn('users', 'preferred_contact_method'));
        $this->assertFalse(Schema::hasColumn('matches', 'reasons'));
    }

    public function test_indexes_cover_catalog_matching_and_unique_mutation_guards(): void
    {
        $expected = [
            'items' => [
                'items_catalog_index' => ['status', 'type', 'published_at'],
                'items_category_status_type_index' => ['category_id', 'status', 'type'],
                'items_district_event_date_index' => ['district_id', 'event_date'],
                'items_metro_event_date_index' => ['metro_station_id', 'event_date'],
            ],
            'matches' => [
                'matches_source_score_index' => ['source_item_id', 'score'],
                'matches_directed_pair_unique' => ['source_item_id', 'candidate_item_id'],
            ],
            'responses' => ['responses_one_active_unique' => ['item_id', 'responder_id', 'active_marker']],
            'reports' => [
                'reports_one_open_unique' => ['item_id', 'reporter_id', 'open_marker'],
                'reports_status_created_index' => ['status', 'created_at'],
            ],
            'favorites' => ['favorites_user_item_unique' => ['user_id', 'item_id']],
        ];
        foreach ($expected as $table => $indexes) {
            $actual = collect(Schema::getIndexes($table))->keyBy('name');
            foreach ($indexes as $name => $columns) {
                $this->assertTrue($actual->has($name), $name);
                $this->assertSame($columns, $actual[$name]['columns']);
                if (str_ends_with($name, '_unique')) {
                    $this->assertTrue($actual[$name]['unique']);
                }
            }
        }
        // FULLTEXT is intentionally MySQL-only; SQLite tests use the LIKE search fallback.
        $this->assertFalse(collect(Schema::getIndexes('items'))->contains('name', 'items_search_fulltext'));
    }

    public function test_mysql_schema_compiles_in_pretend_mode_without_mysql_connection_or_ddl(): void
    {
        // Reuse only the existing SQLite PDO as a placeholder. pretend() never executes SQL.
        $connection = new MySqlConnection(DB::connection()->getPdo(), 'compiled_only', '', [
            'driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]);
        $sqliteSchema = Schema::getFacadeRoot();
        try {
            Schema::swap($connection->getSchemaBuilder());
            $queries = $connection->pretend(function (): void {
                foreach ([
                    '0001_01_01_000000_create_users_table.php',
                    '2026_11_05_000001_create_personal_access_tokens_table.php',
                    '2026_11_05_000002_create_domain_tables.php',
                ] as $file) {
                    $migration = require database_path('migrations/'.$file);
                    $migration->up();
                }
            });
        } finally {
            Schema::swap($sqliteSchema);
        }
        $sql = implode(PHP_EOL, array_column($queries, 'query'));
        $this->assertStringContainsString('fulltext `items_search_fulltext`(`title`, `description`, `brand`, `distinctive_features`)', $sql);
        $this->assertStringContainsString('`active_marker` tinyint unsigned as (CASE WHEN status IN', $sql);
        $this->assertStringContainsString('`open_marker` tinyint unsigned as (CASE WHEN status =', $sql);
        $this->assertStringContainsString('responses_one_active_unique', $sql);
        $this->assertStringContainsString('reports_one_open_unique', $sql);
        $this->assertStringContainsString('ADD CONSTRAINT `items_location_required` CHECK', $sql);
        $this->assertStringNotContainsString('CREATE TRIGGER', $sql);
        $this->assertStringNotContainsString('NOCASE', $sql);
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(0, User::count());
    }

    public function test_email_is_lowercase_trimmed_and_unique_case_insensitively(): void
    {
        $user = User::factory()->create(['email' => '  PERSON@Example.TEST  ']);
        $this->assertSame('person@example.test', $user->email);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'person@example.test']);
        $this->assertConstraint(fn () => User::factory()->create(['email' => 'PERSON@example.test']));
        $this->assertSame(1, User::count());
    }

    public function test_model_guards_block_roles_ownership_status_and_audit_mass_assignment(): void
    {
        $guarded = [
            User::class => ['role', 'email_verified_at', 'remember_token', 'created_at', 'updated_at'],
            Item::class => ['user_id', 'status', 'resolution', 'published_at', 'closed_at', 'deleted_at', 'created_at'],
            ItemPhoto::class => ['item_id', 'is_cover', 'created_at'],
            ItemMatch::class => ['source_item_id', 'candidate_item_id', 'score', 'level', 'reasons_json', 'breakdown', 'date_difference', 'algorithm_version', 'matching_fingerprint', 'dismissed_at', 'calculated_at', 'created_at'],
            ItemResponse::class => ['item_id', 'responder_id', 'status', 'active_marker', 'created_at'],
            Report::class => ['item_id', 'reporter_id', 'status', 'moderator_id', 'moderator_note', 'resolved_at', 'open_marker'],
            Favorite::class => ['user_id', 'item_id', 'created_at'],
            ModerationLog::class => ['moderator_id', 'item_id', 'report_id', 'action', 'details_json', 'created_at'],
        ];
        foreach ($guarded as $class => $fields) {
            $model = new $class;
            foreach ($fields as $field) {
                $this->assertFalse($model->isFillable($field), $class.':'.$field);
            }
        }
        $this->assertSame(Role::User, (new User)->role);
        $this->assertSame(ContactMethod::Email, (new User)->preferred_contact);
    }

    public function test_user_contacts_and_secrets_are_hidden_even_in_nested_item_serialization(): void
    {
        $user = User::factory()->withPhone()->withTelegram()->create();
        $item = Item::factory()->for($user)->create()->load('user');
        foreach ([$user->toArray(), $item->toArray()['user']] as $serialized) {
            foreach (['email', 'phone', 'telegram', 'preferred_contact', 'email_verified_at', 'password', 'remember_token'] as $field) {
                $this->assertArrayNotHasKey($field, $serialized);
            }
            $this->assertSame($user->id, $serialized['id']);
            $this->assertSame($user->name, $serialized['name']);
        }
    }

    public function test_backed_enums_roles_and_date_only_casts_are_consistent(): void
    {
        $user = User::factory()->admin()->withPhone()->create();
        $item = Item::factory()->lost()->closed()->for($user)->create([
            'event_date' => '2026-10-02', 'event_time_from' => '09:30:00', 'event_time_to' => '10:00:00',
        ])->fresh();
        $this->assertTrue($user->isAdmin());
        $this->assertTrue($user->isModerator());
        $this->assertFalse(User::factory()->make()->isModerator());
        $this->assertTrue(User::factory()->moderator()->make()->isModerator());
        $this->assertFalse(User::factory()->moderator()->make()->isAdmin());
        $this->assertSame(ItemType::Found, ItemType::Lost->opposite());
        $this->assertSame(ItemType::Lost, ItemType::Found->opposite());
        $this->assertSame(ItemType::Lost, $item->type);
        $this->assertSame(ItemStatus::Closed, $item->status);
        $this->assertSame(ItemResolution::Returned, $item->resolution);
        $this->assertSame(ContactMethod::Email, $item->contact_method);
        $this->assertSame(ContactMethod::Phone, $user->preferred_contact);
        $this->assertInstanceOf(CarbonImmutable::class, $item->event_date);
        $this->assertSame('2026-10-02', $item->getRawOriginal('event_date'));
        $this->assertSame('09:30:00', $item->event_time_from);
        $this->assertInstanceOf(CarbonImmutable::class, $item->closed_at);
    }

    public function test_reference_factories_and_active_scopes_work(): void
    {
        $category = Category::factory()->create();
        $district = District::factory()->create();
        $station = MetroStation::factory()->for($district)->create();
        Category::factory()->inactive()->create();
        District::factory()->inactive()->create();
        MetroStation::factory()->inactive()->for($district)->create();
        $this->assertSame([$category->id], Category::active()->pluck('id')->all());
        $this->assertSame([$district->id], District::active()->pluck('id')->all());
        $this->assertSame([$station->id], MetroStation::active()->pluck('id')->all());
        $this->assertTrue($station->district->is($district));
        $this->assertSame(2, $district->metroStations()->count());
    }

    public function test_item_factory_supports_metro_only_location_and_genuine_private_webp_photos(): void
    {
        $this->assertTrue(function_exists('imagewebp'));
        $item = Item::factory()->atMetro()->withPhotos(2)->create();
        $this->assertNull($item->district_id);
        $this->assertInstanceOf(MetroStation::class, $item->metroStation);
        $this->assertLessThanOrEqual(CarbonImmutable::today('Europe/Minsk')->format('Y-m-d'), $item->event_date->format('Y-m-d'));
        $this->assertCount(2, $item->photos);
        foreach ($item->photos as $photo) {
            $this->assertWebp($photo);
        }
        $this->assertSame(1, $item->photos()->where('is_cover', true)->count());
        $this->assertTrue($item->photos()->first()->is_cover);
    }

    public function test_photos_sort_by_order_then_id_and_hide_storage_metadata(): void
    {
        $item = Item::factory()->create();
        $last = ItemPhoto::factory()->for($item)->create(['sort_order' => 2]);
        $first = ItemPhoto::factory()->for($item)->create(['sort_order' => 1]);
        $second = ItemPhoto::factory()->for($item)->create(['sort_order' => 1]);
        $this->assertSame([$first->id, $second->id, $last->id], $item->photos()->pluck('id')->all());
        $this->assertTrue($first->fresh()->is_cover);
        $this->assertFalse($second->fresh()->is_cover);
        $this->assertFalse($last->fresh()->is_cover);
        $this->assertArrayNotHasKey('path', $first->toArray());
        $this->assertArrayNotHasKey('disk', $first->toArray());
    }

    public function test_published_and_active_scopes_exclude_every_nonpublic_state_even_with_trashed(): void
    {
        $visible = Item::factory()->published()->create();
        Item::factory()->draft()->create();
        Item::factory()->hidden()->create();
        Item::factory()->closed()->create();
        $deleted = Item::factory()->published()->create();
        $deleted->delete();
        $this->assertSame([$visible->id], Item::published()->pluck('id')->all());
        $this->assertSame([$visible->id], Item::active()->pluck('id')->all());
        $this->assertSame([$visible->id], Item::withTrashed()->published()->pluck('id')->all());
        $this->assertSame([$visible->id], Item::withTrashed()->active()->pluck('id')->all());
        $this->assertSoftDeleted($deleted);
    }

    public function test_foreign_keys_restrict_reference_and_user_deletion_after_item_soft_delete(): void
    {
        $item = Item::factory()->atMetro()->create();
        $item->forceFill(['district_id' => $item->metroStation->district_id])->save();
        $item->delete();
        foreach ([$item->category, $item->district, $item->metroStation, $item->user] as $referenced) {
            $this->assertConstraint(fn () => $referenced->delete());
        }
        $this->assertDatabaseHas('items', ['id' => $item->id]);
    }

    public function test_response_report_and_audit_relationships_keep_soft_deleted_item_history(): void
    {
        $item = Item::factory()->create();
        $response = ItemResponse::factory()->for($item)->create();
        $report = Report::factory()->resolved()->for($item)->create();
        $log = ModerationLog::factory()->for($item)->for($report)->for($report->moderator, 'moderator')->create();
        $item->delete();
        $this->assertTrue($response->fresh()->item->trashed());
        $this->assertTrue($report->fresh()->item->trashed());
        $this->assertTrue($log->fresh()->item->trashed());
        $this->assertTrue($response->responder->responses()->whereKey($response->id)->exists());
        $this->assertTrue($report->reporter->reports()->whereKey($report->id)->exists());
        $this->assertTrue($report->moderator->moderationLogs()->whereKey($log->id)->exists());
        $this->assertTrue($report->moderationLogs()->whereKey($log->id)->exists());
        $this->assertArrayNotHasKey('updated_at', $log->getAttributes());
        $this->assertIsArray($log->details_json);
    }

    public function test_match_factory_casts_directed_pairs_and_prevents_duplicates(): void
    {
        $match = ItemMatch::factory()->create()->fresh();
        $this->assertSame('62.00', $match->score);
        $this->assertIsArray($match->reasons_json);
        $this->assertIsArray($match->breakdown);
        $this->assertSame(0, $match->date_difference);
        $this->assertInstanceOf(CarbonImmutable::class, $match->calculated_at);
        $this->assertSame(ItemType::Lost, $match->sourceItem->type);
        $this->assertSame(ItemType::Found, $match->candidateItem->type);
        $this->assertConstraint(fn () => ItemMatch::factory()->create([
            'source_item_id' => $match->source_item_id, 'candidate_item_id' => $match->candidate_item_id,
        ]));
        $reverse = ItemMatch::factory()->create([
            'source_item_id' => $match->candidate_item_id, 'candidate_item_id' => $match->source_item_id,
        ]);
        $this->assertNotSame($match->id, $reverse->id);
        $this->assertSame(2, ItemMatch::count());
    }

    public function test_favorites_have_unique_user_item_identity_and_relationships(): void
    {
        $favorite = Favorite::factory()->create();
        $this->assertTrue($favorite->user->favorites()->whereKey($favorite->id)->exists());
        $this->assertTrue($favorite->item->favorites()->whereKey($favorite->id)->exists());
        $this->assertConstraint(fn () => Favorite::factory()->create([
            'user_id' => $favorite->user_id, 'item_id' => $favorite->item_id,
        ]));
        $this->assertSame(1, Favorite::count());
    }

    #[DataProvider('activeResponseStatuses')]
    public function test_generated_response_guard_rejects_second_active_response(string $status): void
    {
        $response = ItemResponse::factory()->create(['status' => $status])->fresh();
        $this->assertSame(1, $response->active_marker);
        $this->assertConstraint(fn () => ItemResponse::factory()->create([
            'item_id' => $response->item_id, 'responder_id' => $response->responder_id,
        ]));
        $this->assertSame(1, ItemResponse::count());
    }

    public static function activeResponseStatuses(): array
    {
        return [['new'], ['viewed'], ['accepted']];
    }

    public function test_rejected_history_allows_new_response_but_status_update_cannot_bypass_guard(): void
    {
        $history = ItemResponse::factory()->rejected()->create()->fresh();
        $ids = ['item_id' => $history->item_id, 'responder_id' => $history->responder_id];
        $another = ItemResponse::factory()->rejected()->create($ids)->fresh();
        $active = ItemResponse::factory()->accepted()->create($ids)->fresh();
        $this->assertNull($history->active_marker);
        $this->assertNull($another->active_marker);
        $this->assertSame(1, $active->active_marker);
        $this->assertConstraint(fn () => $history->forceFill(['status' => ResponseStatus::New])->save());
        $this->assertSame(ResponseStatus::Rejected, $history->fresh()->status);
        $active->forceFill(['status' => ResponseStatus::Rejected])->save();
        $next = ItemResponse::factory()->create($ids)->fresh();
        $this->assertSame(1, $next->active_marker);
        $this->assertSame(4, ItemResponse::count());
    }

    public function test_generated_report_guard_prevents_duplicate_open_reports(): void
    {
        $report = Report::factory()->create()->fresh();
        $this->assertSame(ReportStatus::Open, $report->status);
        $this->assertSame(ReportReason::Spam, $report->reason);
        $this->assertSame(1, $report->open_marker);
        $this->assertConstraint(fn () => Report::factory()->create([
            'item_id' => $report->item_id, 'reporter_id' => $report->reporter_id,
        ]));
        $this->assertSame(1, Report::count());
    }

    #[DataProvider('closedReportStatuses')]
    public function test_closed_report_history_allows_new_open_report(string $status): void
    {
        $history = Report::factory()->resolved()->create(['status' => $status])->fresh();
        $ids = ['item_id' => $history->item_id, 'reporter_id' => $history->reporter_id];
        $secondHistory = Report::factory()->dismissed()->create($ids)->fresh();
        $open = Report::factory()->create($ids)->fresh();
        $this->assertNull($history->open_marker);
        $this->assertNull($secondHistory->open_marker);
        $this->assertSame(1, $open->open_marker);
        $this->assertConstraint(fn () => $history->forceFill(['status' => ReportStatus::Open])->save());
        $this->assertSame(3, Report::count());
    }

    public static function closedReportStatuses(): array
    {
        return [['resolved'], ['dismissed']];
    }

    public function test_generated_markers_cannot_be_manually_written(): void
    {
        $response = ItemResponse::factory()->create();
        $report = Report::factory()->create();
        $this->assertConstraint(fn () => DB::table('responses')->where('id', $response->id)->update(['active_marker' => null]));
        $this->assertConstraint(fn () => DB::table('reports')->where('id', $report->id)->update(['open_marker' => null]));
        $this->assertArrayNotHasKey('active_marker', $response->fresh()->toArray());
        $this->assertArrayNotHasKey('open_marker', $report->fresh()->toArray());
    }

    #[DataProvider('invalidItemAttributes')]
    public function test_database_guards_reject_invalid_location_time_coordinates_and_text(array $attributes): void
    {
        $this->assertConstraint(fn () => Item::factory()->create($attributes));
        $this->assertSame(0, Item::count());
    }

    public static function invalidItemAttributes(): array
    {
        return [
            'no location' => [['district_id' => null, 'metro_station_id' => null]],
            'time order' => [['event_time_from' => '15:00:00', 'event_time_to' => '14:59:00']],
            'latitude high' => [['latitude' => 90.0000001]],
            'latitude low' => [['latitude' => -90.0000001]],
            'longitude high' => [['longitude' => 180.0000001]],
            'longitude low' => [['longitude' => -180.0000001]],
            'description length' => [['description' => str_repeat('я', 5001)]],
            'features length' => [['distinctive_features' => str_repeat('я', 1001)]],
        ];
    }

    public function test_nullable_time_and_coordinate_boundary_values_are_valid(): void
    {
        $item = Item::factory()->create([
            'event_time_from' => null, 'event_time_to' => '23:59:59',
            'latitude' => -90, 'longitude' => 180,
            'description' => str_repeat('я', 5000), 'distinctive_features' => str_repeat('я', 1000),
        ]);
        $this->assertSame('-90.0000000', $item->latitude);
        $this->assertSame('180.0000000', $item->longitude);
        $this->assertNull($item->event_time_from);
    }

    public function test_item_policy_enforces_guest_visibility_owner_actions_and_moderator_boundaries(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $moderator = User::factory()->moderator()->create();
        $admin = User::factory()->admin()->create();
        $published = Item::factory()->for($owner)->create();
        $draft = Item::factory()->draft()->for($owner)->create();
        $hidden = Item::factory()->hidden()->for($owner)->create();
        $closed = Item::factory()->closed()->for($owner)->create();
        $policy = new ItemPolicy;
        $this->assertTrue($policy->viewAny(null));
        $this->assertTrue($policy->view(null, $published));
        foreach ([$draft, $hidden, $closed] as $private) {
            $this->assertFalse($policy->view(null, $private));
            $this->assertFalse($policy->view($other, $private));
            $this->assertTrue($policy->view($owner, $private));
            $this->assertTrue($policy->view($moderator, $private));
            $this->assertTrue($policy->view($admin, $private));
        }
        foreach ([$owner, $other, $moderator, $admin] as $user) {
            $this->assertTrue($policy->create($user));
        }
        $this->assertTrue($policy->update($owner, $published));
        $this->assertTrue($policy->delete($admin, $published));
        $this->assertFalse($policy->update($moderator, $published));
        $this->assertFalse($policy->delete($other, $published));
        $this->assertTrue($policy->close($owner, $draft));
        $this->assertTrue($policy->close($owner, $published));
        $this->assertFalse($policy->close($owner, $closed));
        $this->assertFalse($policy->close($owner, $hidden));
        $this->assertFalse($policy->close($admin, $published));
        $this->assertTrue($policy->viewMatches($owner, $published));
        $this->assertFalse($policy->viewMatches($admin, $published));
        $this->assertFalse($policy->revealContact($owner, $published));
        $this->assertTrue($policy->revealContact($other, $published));
        $this->assertFalse($policy->revealContact($other, $hidden));
        $this->assertTrue($policy->moderate($moderator, $published));
        $this->assertTrue($policy->moderate($admin, $published));
        $this->assertFalse($policy->moderate($owner, $published));
        $published->delete();
        $this->assertFalse($policy->view($admin, $published));
        $this->assertFalse($policy->update($owner, $published));
        $this->assertFalse($policy->delete($admin, $published));
        $this->assertFalse($policy->revealContact($other, $published));
    }

    public function test_report_response_policies_and_gate_have_no_blanket_admin_owner_bypass(): void
    {
        $response = ItemResponse::factory()->create();
        $owner = $response->item->user;
        $responder = $response->responder;
        $admin = User::factory()->admin()->create();
        $moderator = User::factory()->moderator()->create();
        $report = Report::factory()->for($response->item)->create();
        $responsePolicy = new ItemResponsePolicy;
        $reportPolicy = new ReportPolicy;
        $this->assertTrue($responsePolicy->update($owner, $response));
        $this->assertTrue($responsePolicy->view($responder, $response));
        $this->assertFalse($responsePolicy->update($responder, $response));
        $this->assertFalse($responsePolicy->update($admin, $response));
        $this->assertTrue($reportPolicy->viewAny($admin));
        $this->assertTrue($reportPolicy->update($moderator, $report));
        $this->assertFalse($reportPolicy->update($responder, $report));
        $this->assertFalse(Gate::forUser($admin)->allows('viewMatches', $response->item));
        $this->assertFalse(Gate::forUser($admin)->allows('close', $response->item));
        $this->assertFalse(Gate::forUser($admin)->allows('update', $response));
        $this->assertTrue(Gate::forUser($owner)->allows('update', $response));
    }

    public function test_reference_seed_is_idempotent_and_uses_only_the_36_operational_stations(): void
    {
        $seeder = new ReferenceDataSeeder;
        $seeder->run();
        $ids = MetroStation::orderBy('id')->pluck('id')->all();
        $seeder->run();
        $this->assertSame(10, Category::count());
        $this->assertSame(9, District::count());
        $this->assertSame(36, MetroStation::count());
        $this->assertSame($ids, MetroStation::orderBy('id')->pluck('id')->all());
        $this->assertSame(15, MetroStation::where('line', 'moskovskaya')->count());
        $this->assertSame(14, MetroStation::where('line', 'avtozavodskaya')->count());
        $this->assertSame(7, MetroStation::where('line', 'zelenoluzhskaya')->count());
        $this->assertDatabaseHas('categories', ['slug' => 'documents']);
        $this->assertDatabaseHas('categories', ['slug' => 'keys']);
        $this->assertDatabaseHas('metro_stations', ['slug' => 'slutskiy-gostinets']);
        $this->assertDatabaseMissing('metro_stations', ['slug' => 'ploshchad-bangalor']);
        $this->assertSame(36, MetroStation::active()->count());
    }

    public function test_demo_seed_is_idempotent_with_real_photos_fixed_roles_and_a_high_scoring_pair(): void
    {
        $this->withDemoPassword('Database-test-only-secret42', function (): void {
            $seeder = (new DatabaseSeeder)->setContainer($this->app);
            $seeder->__invoke();
            $itemIds = Item::orderBy('id')->pluck('id')->all();
            $files = Storage::disk('item_photos')->allFiles();
            sort($files);
            $hash = User::where('email', 'user1@example.test')->value('password');
            $counts = $this->demoCounts();
            $seeder->__invoke();
            $secondFiles = Storage::disk('item_photos')->allFiles();
            sort($secondFiles);
            $this->assertSame($counts, $this->demoCounts());
            $this->assertSame($itemIds, Item::orderBy('id')->pluck('id')->all());
            $this->assertSame($files, $secondFiles);
            $this->assertSame($hash, User::where('email', 'user1@example.test')->value('password'));
            $this->assertSame(4, User::count());
            $this->assertSame(32, Item::count());
            $this->assertSame(26, Item::published()->count());
            $this->assertSame(2, Item::where('status', 'draft')->count());
            $this->assertSame(2, Item::where('status', 'hidden')->count());
            $this->assertSame(2, Item::where('status', 'closed')->count());
            $this->assertSame(4, ItemResponse::count());
            $this->assertSame(3, Report::count());
            $this->assertSame(3, Favorite::count());
            $this->assertSame(2, ModerationLog::count());
            foreach (['user1@example.test' => Role::User, 'user2@example.test' => Role::User, 'moderator@example.test' => Role::Moderator, 'admin@example.test' => Role::Admin] as $email => $role) {
                $user = User::where('email', $email)->firstOrFail();
                $this->assertSame($role, $user->role);
                $this->assertTrue(Hash::check('Database-test-only-secret42', $user->password));
            }
            foreach (Item::with('photos')->get() as $item) {
                if ($item->status === ItemStatus::Draft) {
                    $this->assertCount(0, $item->photos);
                } else {
                    $this->assertGreaterThanOrEqual(1, $item->photos->count());
                    $this->assertLessThanOrEqual(5, $item->photos->count());
                    $this->assertSame(1, $item->photos->where('is_cover', true)->count());
                    $this->assertTrue($item->photos->first()->is_cover);
                }
            }
            foreach (ItemPhoto::all() as $photo) {
                $this->assertWebp($photo);
            }
            $pair = Item::where('title', 'Связка ключей Honda с красным ремешком')->with('category')->get();
            $this->assertCount(2, $pair);
            $score = app(MatchService::class)->score($pair[0], $pair[1]);
            $this->assertTrue($score['eligible']);
            $this->assertGreaterThanOrEqual(70, $score['score']);
            $this->assertTrue(ItemMatch::where('source_item_id', $pair[0]->id)->where('candidate_item_id', $pair[1]->id)->exists());
            $this->assertFalse(ItemMatch::whereHas('sourceItem', fn ($query) => $query->where('status', '!=', 'published'))->exists());
            $this->assertFalse(ItemMatch::whereHas('candidateItem', fn ($query) => $query->where('status', '!=', 'published'))->exists());
        });
    }

    #[DataProvider('emptyDemoPasswords')]
    public function test_seed_requires_explicit_nonblank_demo_password_before_touching_tables(?string $password): void
    {
        $this->withDemoPassword($password, function (): void {
            $this->assertRuntimeFailure(fn () => (new DatabaseSeeder)->run(), 'DEMO_PASSWORD');
            $this->assertSame(0, User::count());
            $this->assertSame(0, Category::count());
            $this->assertSame(0, Item::count());
            $this->assertSame([], Storage::disk('item_photos')->allFiles());
        });
    }

    public static function emptyDemoPasswords(): array
    {
        return [[null], [''], ['   ']];
    }

    public function test_every_demo_seeder_refuses_production_without_side_effects(): void
    {
        $environment = $this->app->environment();
        $this->app->instance('env', 'production');
        try {
            foreach ([DatabaseSeeder::class, DemoDataSeeder::class, ReferenceDataSeeder::class] as $class) {
                $this->assertRuntimeFailure(fn () => (new $class)->run(), 'local');
            }
            $this->assertSame(0, User::count());
            $this->assertSame(0, Category::count());
            $this->assertSame(0, Item::count());
            $this->assertSame([], Storage::disk('item_photos')->allFiles());
        } finally {
            $this->app->instance('env', $environment);
        }
    }

    public function test_failed_seed_rolls_back_database_and_cleans_only_new_unreferenced_photos(): void
    {
        Storage::disk('item_photos')->put('unrelated.txt', 'keep');
        $this->mock(MatchService::class, function ($mock): void {
            $mock->shouldReceive('refreshAffected')->once()->andThrow(new RuntimeException('Тестовый сбой пересчёта.'));
        });
        $this->withDemoPassword('Database-test-only-secret42', function (): void {
            $this->assertRuntimeFailure(fn () => (new DatabaseSeeder)->setContainer($this->app)->__invoke(), 'Тестовый сбой');
        });
        foreach ($this->demoCounts() as $count) {
            $this->assertSame(0, $count);
        }
        $this->assertSame(0, Category::count());
        $this->assertSame(0, District::count());
        $this->assertSame(0, MetroStation::count());
        $this->assertSame(['unrelated.txt'], Storage::disk('item_photos')->allFiles());
    }

    public function test_failed_rerun_keeps_existing_referenced_photos_and_demo_records(): void
    {
        $this->withDemoPassword('Database-test-only-secret42', function (): void {
            $seeder = (new DatabaseSeeder)->setContainer($this->app);
            $seeder->__invoke();
            $counts = $this->demoCounts();
            $files = Storage::disk('item_photos')->allFiles();
            sort($files);
            $this->mock(MatchService::class, function ($mock): void {
                $mock->shouldReceive('refreshAffected')->once()->andThrow(new RuntimeException('Тестовый сбой повторного пересчёта.'));
            });
            $this->assertRuntimeFailure(fn () => $seeder->__invoke(), 'Тестовый сбой');
            $remaining = Storage::disk('item_photos')->allFiles();
            sort($remaining);
            $this->assertSame($counts, $this->demoCounts());
            $this->assertSame($files, $remaining);
        });
    }

    public function test_fixture_writer_refuses_path_traversal_non_uuid_names_and_oversized_images(): void
    {
        $this->assertRuntimeFailure(fn () => WebpFixture::write('item_photos', '../other.webp'), 'UUID');
        $this->assertRuntimeFailure(fn () => WebpFixture::write('item_photos', 'original-name.webp'), 'UUID');
        $this->assertRuntimeFailure(fn () => WebpFixture::write('item_photos', '12345678-1234-1234-1234-123456789012.webp', 0, 1601, 240), 'размер');
        $this->assertSame([], Storage::disk('item_photos')->allFiles());
    }

    private function assertConstraint(callable $operation): void
    {
        try {
            $operation();
        } catch (QueryException $exception) {
            $this->assertNotEmpty($exception->errorInfo);

            return;
        }
        $this->fail('Ожидалось отклонение операции ограничением базы данных.');
    }

    private function assertRuntimeFailure(callable $operation, string $message): void
    {
        try {
            $operation();
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }
        $this->fail('Ожидался безопасный отказ демонстрационной операции.');
    }

    private function assertWebp(ItemPhoto $photo): void
    {
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.webp\z/i', $photo->path);
        $this->assertSame('item_photos', $photo->disk);
        $this->assertSame('image/webp', $photo->mime_type);
        $this->assertGreaterThan(0, $photo->size_bytes);
        $bytes = Storage::disk($photo->disk)->get($photo->path);
        $this->assertSame($photo->size_bytes, strlen($bytes));
        $dimensions = getimagesizefromstring($bytes);
        $this->assertIsArray($dimensions);
        $this->assertSame('image/webp', $dimensions['mime']);
        $this->assertSame($photo->width, $dimensions[0]);
        $this->assertSame($photo->height, $dimensions[1]);
        $this->assertLessThanOrEqual(1600, $dimensions[0]);
        $this->assertLessThanOrEqual(1600, $dimensions[1]);
        $this->assertStringStartsWith(storage_path('framework/testing/disks/database-test-'.getmypid()), Storage::disk($photo->disk)->path($photo->path));
        // Windows stat mode cannot represent Flysystem's POSIX public/private bits.
        // Actual privacy comes from the non-public root and the authorized photo route.
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('private', Storage::disk($photo->disk)->getVisibility($photo->path));
        }
    }

    private function demoCounts(): array
    {
        return [User::count(), Item::count(), ItemPhoto::count(), ItemMatch::count(), ItemResponse::count(), Favorite::count(), Report::count(), ModerationLog::count()];
    }

    private function withDemoPassword(?string $password, callable $operation): void
    {
        $oldEnv = $_ENV['DEMO_PASSWORD'] ?? null;
        $hadEnv = array_key_exists('DEMO_PASSWORD', $_ENV);
        $oldServer = $_SERVER['DEMO_PASSWORD'] ?? null;
        $hadServer = array_key_exists('DEMO_PASSWORD', $_SERVER);
        $oldProcess = getenv('DEMO_PASSWORD');
        if ($password === null) {
            unset($_ENV['DEMO_PASSWORD'], $_SERVER['DEMO_PASSWORD']);
            putenv('DEMO_PASSWORD');
        } else {
            $_ENV['DEMO_PASSWORD'] = $_SERVER['DEMO_PASSWORD'] = $password;
            putenv('DEMO_PASSWORD='.$password);
        }
        try {
            $operation();
        } finally {
            if ($hadEnv) {
                $_ENV['DEMO_PASSWORD'] = $oldEnv;
            } else {
                unset($_ENV['DEMO_PASSWORD']);
            }
            if ($hadServer) {
                $_SERVER['DEMO_PASSWORD'] = $oldServer;
            } else {
                unset($_SERVER['DEMO_PASSWORD']);
            }
            putenv($oldProcess === false ? 'DEMO_PASSWORD' : 'DEMO_PASSWORD='.$oldProcess);
        }
    }
}
