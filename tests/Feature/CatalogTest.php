<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\District;
use App\Models\Item;
use App\Models\MetroStation;
use App\Models\User;
use App\Services\CatalogService;
use App\Services\PhotoService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Category $category;

    private District $district;

    private MetroStation $station;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(PhotoService::DISK);
        $this->owner = User::factory()->create([
            'email' => 'catalog-private@example.test', 'phone' => '+375291234567', 'telegram' => 'catalog_secret',
        ]);
        $this->category = Category::factory()->create();
        $this->district = District::factory()->create();
        $this->station = MetroStation::factory()->create(['district_id' => $this->district->id]);
    }

    public function test_public_catalog_only_lists_published_nondeleted_and_fixes_page_size_at_twelve(): void
    {
        for ($i = 0; $i < 27; $i++) {
            $this->item();
        }

        foreach (['draft', 'hidden', 'closed'] as $status) {
            $this->item(['status' => $status]);
        }

        $this->item()->delete();
        $response = $this->getJson('/api/items?per_page=1000')->assertOk()
            ->assertJsonCount(12, 'data')->assertJsonPath('meta.per_page', 12)
            ->assertJsonPath('meta.total', 27)->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonStructure(['data', 'meta' => ['current_page', 'last_page', 'per_page', 'total'], 'links' => ['first', 'last', 'prev', 'next']]);
        $this->assertNull($response->json('links.prev'));
        $this->assertStringContainsString('page=2', $response->json('links.next'));
        $this->getJson('/api/items?page=3')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.total', 27);

        foreach ($response->json('data') as $item) {
            $this->assertSame('published', $item['status']);
        }
    }

    public function test_all_catalog_filters_are_combined_with_and_including_search_group(): void
    {
        $base = [
            'type' => 'lost', 'brand' => 'Sony', 'event_date' => '2026-10-20',
            'metro_station_id' => $this->station->id,
        ];
        $target = $this->item($base, true);
        $this->item(array_replace($base, ['type' => 'found']), true);
        $this->item(array_replace($base, ['category_id' => Category::factory()->create()->id]), true);
        $this->item(array_replace($base, ['district_id' => District::factory()->create()->id]), true);
        $this->item(array_replace($base, ['metro_station_id' => MetroStation::factory()->create()->id]), true);
        $this->item(array_replace($base, ['event_date' => '2026-10-19']), true);
        $this->item(array_replace($base, ['event_date' => '2026-10-22']), true);
        $this->item(array_replace($base, ['brand' => 'Other', 'color' => 'Sony']), false);
        $this->item(array_replace($base, ['brand' => 'Other']), true);
        $this->item(array_replace($base, ['status' => 'hidden', 'color' => 'Sony']), true);
        $filters = [
            'q' => 'Sony', 'type' => 'lost', 'category_id' => $this->category->id,
            'district_id' => $this->district->id, 'metro_station_id' => $this->station->id,
            'date_from' => '2026-10-20', 'date_to' => '2026-10-21', 'has_photo' => 1,
        ];
        $this->getJson('/api/items?'.http_build_query($filters))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id)->assertJsonPath('meta.total', 1);
    }

    public function test_date_range_is_inclusive_and_photo_zero_and_one_filters_are_distinct(): void
    {
        $start = $this->item(['event_date' => '2026-10-01'], true);
        $end = $this->item(['event_date' => '2026-10-03']);
        $this->item(['event_date' => '2026-09-30']);
        $this->item(['event_date' => '2026-10-04'], true);
        $this->getJson('/api/items?date_from=2026-10-01&date_to=2026-10-03&has_photo=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $start->id);
        $this->getJson('/api/items?date_from=2026-10-01&date_to=2026-10-03&has_photo=0')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $end->id);
    }

    public function test_newest_oldest_and_relevance_without_query_have_deterministic_tie_breaking(): void
    {
        $early = $this->item(['published_at' => '2026-10-01 09:00:00']);
        $late1 = $this->item(['published_at' => '2026-10-02 09:00:00']);
        $late2 = $this->item(['published_at' => '2026-10-02 09:00:00']);
        $this->getJson('/api/items')->assertOk()->assertJsonPath('data.*.id', [$late2->id, $late1->id, $early->id]);
        $this->getJson('/api/items?sort=oldest')->assertOk()->assertJsonPath('data.*.id', [$early->id, $late1->id, $late2->id]);
        $this->getJson('/api/items?sort=relevance')->assertOk()->assertJsonPath('data.*.id', [$late2->id, $late1->id, $early->id]);
    }

    #[DataProvider('searchableFields')]
    public function test_search_covers_text_fields_color_short_tokens_and_russian_case_folding(string $field, string $value, string $term): void
    {
        $target = $this->item([$field => $value]);
        $this->item();
        $this->item([$field => $value, 'status' => 'draft']);
        $this->getJson('/api/items?'.http_build_query(['q' => $term, 'sort' => 'relevance']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id);
    }

    public static function searchableFields(): array
    {
        return [
            'title' => ['title', 'Потерян Кошелёк', 'кошелёк'],
            'description' => ['description', 'Contains an umbrella', 'UMBRELLA'],
            'brand' => ['brand', 'Sony', 'sony'],
            'features' => ['distinctive_features', 'Серебристая гравировка', 'ГРАВИРОВКА'],
            'color' => ['color', 'Красный', 'КРАСНЫЙ'],
            'short brand' => ['brand', 'XR', 'xr'],
        ];
    }

    #[DataProvider('literalTerms')]
    public function test_like_metacharacters_are_literals_and_sql_injection_cannot_expand_results(string $term): void
    {
        $target = $this->item(['title' => 'Literal '.$term.' marker']);
        $this->item(['title' => 'Unrelated text']);
        $this->getJson('/api/items?'.http_build_query(['q' => $term]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id);
    }

    public static function literalTerms(): array
    {
        return [['%'], ['_'], ['!'], ["' OR 1=1 --"]];
    }

    public function test_mysql_search_compiles_bound_fulltext_relevance_and_short_token_color_fallback(): void
    {
        // SQL compilation only: Lead owns real MySQL FULLTEXT integration. Do
        // not create a second database or run migrations from this scoped suite.
        $connection = new MySqlConnection(DB::connection()->getPdo(), ':memory:', '', ['driver' => 'mysql']);
        $builder = (new Builder($connection->query()))->setModel(new Item);
        $builder->select('items.*');
        $method = new ReflectionMethod(CatalogService::class, 'search');
        $hasFullText = $method->invoke(app(CatalogService::class), $builder, 'XR sony');
        $sql = $builder->toSql();
        $this->assertTrue($hasFullText);
        $this->assertStringContainsString('MATCH(items.title, items.description, items.brand, items.distinctive_features)', $sql);
        $this->assertStringContainsString('IN NATURAL LANGUAGE MODE', $sql);
        $this->assertStringContainsString('AS search_relevance', $sql);
        $this->assertStringContainsString("items.color LIKE ? ESCAPE '!'", $sql);
        $this->assertStringContainsString("items.brand LIKE ? ESCAPE '!'", $sql);
        $this->assertStringNotContainsString('XR sony', $sql);
        $this->assertContains('XR sony', $builder->getBindings());
        $this->assertContains('%XR%', $builder->getBindings());
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_catalog_filters_return_validation_errors(array $filters, string $field): void
    {
        $this->getJson('/api/items?'.http_build_query($filters))->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidFilters(): array
    {
        return [
            'long query' => [['q' => str_repeat('я', 201)], 'q'],
            'type' => [['type' => 'hidden'], 'type'],
            'category' => [['category_id' => 999999], 'category_id'],
            'district' => [['district_id' => 'text'], 'district_id'],
            'metro' => [['metro_station_id' => 999999], 'metro_station_id'],
            'photo bool' => [['has_photo' => 2], 'has_photo'],
            'sort' => [['sort' => 'random'], 'sort'],
            'page zero' => [['page' => 0], 'page'],
            'page overflow' => [['page' => 1000001], 'page'],
            'date format' => [['date_from' => '01.10.2026'], 'date_from'],
            'calendar date' => [['date_to' => '2026-02-30'], 'date_to'],
            'reversed dates' => [['date_from' => '2026-10-10', 'date_to' => '2026-10-01'], 'date_to'],
        ];
    }

    public function test_me_items_includes_all_own_nondeleted_statuses_only_and_uses_fixed_pagination(): void
    {
        foreach (['draft', 'published', 'closed', 'hidden'] as $status) {
            for ($i = 0; $i < 4; $i++) {
                $this->item(['status' => $status]);
            }
        }

        $this->item()->delete();
        $other = User::factory()->create();
        $this->item(['user_id' => $other->id, 'status' => 'hidden']);
        Sanctum::actingAs($this->owner);
        $response = $this->getJson('/api/me/items?per_page=500')->assertOk()
            ->assertJsonCount(12, 'data')->assertJsonPath('meta.total', 16)->assertJsonPath('meta.per_page', 12);

        foreach ($response->json('data') as $item) {
            $this->assertSame($this->owner->id, $item['author']['id']);
        }

        $this->getJson('/api/me/items?status=hidden')->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('meta.total', 4);
        $this->getJson('/api/me/items?status=all')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson('/api/items?status=hidden')->assertOk()->assertJsonPath('meta.total', 4);
    }

    public function test_catalog_eager_loads_references_authors_and_photos_with_bounded_queries(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->item(['metro_station_id' => $this->station->id], true);
        }

        $previous = Model::preventsLazyLoading();
        Model::preventLazyLoading(true);
        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $response = $this->getJson('/api/items')->assertOk()->assertJsonCount(12, 'data');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            Model::preventLazyLoading($previous);
        }

        $this->assertLessThanOrEqual(10, count($queries), 'Catalog must not issue a query per item/photo/reference.');
        $json = $response->getContent();

        foreach ([$this->owner->email, $this->owner->phone, $this->owner->telegram] as $contact) {
            $this->assertStringNotContainsString($contact, $json);
        }

        $this->assertStringNotContainsString('"disk"', $json);
        $this->assertStringNotContainsString('"path"', $json);
    }

    public function test_reference_data_only_exposes_active_references_options_and_frontend_limits(): void
    {
        $category = Category::factory()->create(['sort_order' => 10]);
        $inactiveCategory = Category::factory()->create(['is_active' => false]);
        $inactiveDistrict = District::factory()->create(['is_active' => false]);
        $inactiveStation = MetroStation::factory()->create(['is_active' => false]);
        $response = $this->getJson('/api/reference-data')->assertOk()
            ->assertJsonPath('data.limits.per_page', 12)->assertJsonPath('data.limits.timezone', 'Europe/Minsk')
            ->assertJsonPath('data.limits.photos.max', 5)->assertJsonPath('data.limits.photos.max_size_kb', 5120)
            ->assertJsonPath('data.limits.photos.thumbnail_max_dimension', 1600);
        $this->assertSame([$this->category->id, $category->id], array_column($response->json('data.categories'), 'id'));
        $this->assertNotContains($inactiveCategory->id, array_column($response->json('data.categories'), 'id'));
        $this->assertNotContains($inactiveDistrict->id, array_column($response->json('data.districts'), 'id'));
        $this->assertNotContains($inactiveStation->id, array_column($response->json('data.metro_stations'), 'id'));
        $this->assertSame(['lost', 'found'], array_column($response->json('data.item_types'), 'value'));
        $this->assertSame(['draft', 'published', 'closed', 'hidden'], array_column($response->json('data.item_statuses'), 'value'));
        $this->assertSame(['email', 'phone', 'telegram'], array_column($response->json('data.contact_methods'), 'value'));
        $this->assertSame(['returned', 'owner_found', 'not_found', 'other'], array_column($response->json('data.resolutions'), 'value'));
    }

    public function test_service_relations_are_loaded_and_author_projection_has_no_contacts(): void
    {
        $this->item(['metro_station_id' => $this->station->id], true);
        $item = app(CatalogService::class)->paginate()->items()[0];

        foreach (['user', 'category', 'district', 'metroStation', 'photos'] as $relation) {
            $this->assertTrue($item->relationLoaded($relation));
        }

        $this->assertArrayNotHasKey('email', $item->user->getAttributes());
        $this->assertArrayNotHasKey('phone', $item->user->getAttributes());
        $this->assertArrayNotHasKey('telegram', $item->user->getAttributes());
    }

    private function item(array $overrides = [], bool $photo = false): Item
    {
        $factory = Item::factory()->state(array_replace([
            'user_id' => $this->owner->id, 'category_id' => $this->category->id,
            'district_id' => $this->district->id, 'metro_station_id' => null,
            'type' => 'lost', 'status' => 'published',
            'title' => 'Neutral item', 'description' => 'A plain description',
            'brand' => null, 'color' => 'blue', 'distinctive_features' => null,
            'event_date' => CarbonImmutable::now('Europe/Minsk')->format('Y-m-d'),
            'published_at' => '2026-10-01 12:00:00',
        ], $overrides));

        return ($photo ? $factory->withPhotos() : $factory)->create();
    }
}
