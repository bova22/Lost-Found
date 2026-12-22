<?php

namespace Tests\Feature;

use App\Enums\ItemResolution;
use App\Enums\ItemStatus;
use App\Models\Category;
use App\Models\District;
use App\Models\Item;
use App\Models\ItemPhoto;
use App\Models\MetroStation;
use App\Models\User;
use App\Services\ItemService;
use App\Services\MatchService;
use App\Services\PhotoService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ItemsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(PhotoService::DISK);
        $this->mock(MatchService::class)->shouldReceive('refreshAffected')->andReturnNull()->byDefault();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_mutations_mine_and_contact_require_authentication(): void
    {
        $item = Item::factory()->withPhotos()->create();
        $this->postJson('/api/items', [])->assertUnauthorized();
        $this->patchJson('/api/items/'.$item->id, [])->assertUnauthorized();
        $this->deleteJson('/api/items/'.$item->id)->assertUnauthorized();
        $this->postJson('/api/items/'.$item->id.'/close', ['resolution' => 'other'])->assertUnauthorized();
        $this->getJson('/api/me/items')->assertUnauthorized();
        $this->getJson('/api/items/'.$item->id.'/contact')->assertUnauthorized();
    }

    public function test_published_create_uses_authenticated_owner_and_private_reencoded_photo(): void
    {
        $owner = User::factory()->create(['phone' => '+375 29 123-45-67', 'telegram' => 'private_owner']);
        Sanctum::actingAs($owner);
        $response = $this->post('/api/items', $this->data([
            'photos' => [UploadedFile::fake()->image('original-private.png', 2000, 1000)],
            'event_time_from' => '09:00', 'event_time_to' => '10:30',
        ]), ['Accept' => 'application/json']);
        $response->assertCreated()->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.author.id', $owner->id)->assertJsonCount(1, 'data.photos');
        $item = Item::findOrFail($response->json('data.id'));
        $photo = $item->photos()->firstOrFail();
        $this->assertSame($owner->id, $item->user_id);
        $this->assertNotNull($item->published_at);
        $this->assertSame(1600, $photo->width);
        $this->assertSame(800, $photo->height);
        $this->assertTrue($photo->is_cover);
        Storage::disk(PhotoService::DISK)->assertExists($photo->path);
        $this->assertPrivateJson($response->getContent(), $owner, $photo);
    }

    public function test_published_requires_photo_but_draft_does_not(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/items', $this->data())->assertUnprocessable()->assertJsonValidationErrors('photos');
        $draft = $this->postJson('/api/items', $this->data(['status' => 'draft']))
            ->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonCount(0, 'data.photos');
        $this->assertNull(Item::findOrFail($draft->json('data.id'))->published_at);
        $this->patchJson('/api/items/'.$draft->json('data.id'), ['status' => 'published'])
            ->assertUnprocessable()->assertJsonValidationErrors('photos');
    }

    public function test_draft_can_be_published_via_multipart_post_method_patch(): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->draft()->create();
        Sanctum::actingAs($owner);
        $this->post('/api/items/'.$item->id, [
            '_method' => 'PATCH', 'status' => 'published',
            'photos' => [UploadedFile::fake()->image('photo.jpg')],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertSame(ItemStatus::Published, $item->fresh()->status);
        $this->assertNotNull($item->fresh()->published_at);
    }

    #[DataProvider('protectedFields')]
    public function test_client_cannot_assign_ownership_status_or_audit_fields(string $field, mixed $value): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);
        $this->postJson('/api/items', $this->data(['status' => 'draft', $field => $value]))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('items', 0);
    }

    public static function protectedFields(): array
    {
        return [
            'ownership' => ['user_id', 999], 'null ownership' => ['user_id', null],
            'role' => ['role', 'admin'], 'id' => ['id', 10],
            'hidden status' => ['status', 'hidden'], 'closed status' => ['status', 'closed'],
            'publication audit' => ['published_at', '2020-01-01T00:00:00Z'],
            'closing audit' => ['closed_at', '2020-01-01T00:00:00Z'],
            'soft deletion' => ['deleted_at', '2020-01-01T00:00:00Z'],
            'resolution' => ['resolution', 'returned'], 'path' => ['path', '../secret.webp'],
            'cover' => ['is_cover', true],
        ];
    }

    public function test_service_also_rejects_client_supplied_ownership_without_mass_assignment(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        try {
            app(ItemService::class)->create($owner, $this->data(['status' => 'draft', 'user_id' => $other->id]));
            $this->fail('Service must reject protected ownership.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('user_id', $exception->errors());
        }

        $this->assertDatabaseCount('items', 0);
    }

    #[DataProvider('invalidFields')]
    public function test_domain_validation_rejects_invalid_fields(array $invalid, string $error): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/items', $this->data(['status' => 'draft'] + $invalid))
            ->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertDatabaseCount('items', 0);
    }

    public static function invalidFields(): array
    {
        return [
            'type' => [['type' => 'other'], 'type'],
            'category' => [['category_id' => 999999], 'category_id'],
            'title limit' => [['title' => str_repeat('а', 151)], 'title'],
            'description limit' => [['description' => str_repeat('а', 5001)], 'description'],
            'brand limit' => [['brand' => str_repeat('b', 101)], 'brand'],
            'color limit' => [['color' => str_repeat('c', 101)], 'color'],
            'features limit' => [['distinctive_features' => str_repeat('f', 1001)], 'distinctive_features'],
            'location limit' => [['location_text' => str_repeat('l', 256)], 'location_text'],
            'invalid calendar date' => [['event_date' => '2026-02-30'], 'event_date'],
            'future date' => [['event_date' => '2999-01-01'], 'event_date'],
            'time format' => [['event_time_from' => '25:00'], 'event_time_from'],
            'reversed times' => [['event_time_from' => '12:30', 'event_time_to' => '11:30'], 'event_time_to'],
            'latitude' => [['latitude' => 90.00001], 'latitude'],
            'longitude' => [['longitude' => -180.00001], 'longitude'],
            'contact enum' => [['contact_method' => 'fax'], 'contact_method'],
            'missing phone' => [['contact_method' => 'phone'], 'contact_method'],
            'missing telegram' => [['contact_method' => 'telegram'], 'contact_method'],
        ];
    }

    public function test_location_requires_either_district_or_metro_and_active_references(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/items', $this->data(['status' => 'draft', 'district_id' => null, 'metro_station_id' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('district_id');
        $station = MetroStation::factory()->create();
        $this->postJson('/api/items', $this->data(['status' => 'draft', 'district_id' => null, 'metro_station_id' => $station->id]))
            ->assertCreated();
        $inactive = Category::factory()->create(['is_active' => false]);
        $this->postJson('/api/items', $this->data(['status' => 'draft', 'category_id' => $inactive->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('category_id');
    }

    public function test_today_validation_uses_europe_minsk_not_utc_date(): void
    {
        // UTC is November 5; Minsk is already November 6.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-05T21:30:00Z'));
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/items', $this->data(['status' => 'draft', 'event_date' => '2026-11-06']))
            ->assertCreated()->assertJsonPath('data.event_date', '2026-11-06');
        $this->postJson('/api/items', $this->data(['status' => 'draft', 'event_date' => '2026-11-07']))
            ->assertUnprocessable()->assertJsonValidationErrors('event_date');
    }

    public function test_partial_update_validates_effective_location_and_time_interval(): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->draft()->create([
            'event_time_from' => '12:30:00', 'event_time_to' => '13:30:00',
        ]);
        Sanctum::actingAs($owner);
        $this->patchJson('/api/items/'.$item->id, ['district_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('district_id');
        $this->patchJson('/api/items/'.$item->id, ['event_time_to' => '11:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('event_time_to');
        $this->patchJson('/api/items/'.$item->id, ['event_time_to' => '14:00'])
            ->assertOk()->assertJsonPath('data.event_time_to', '14:00');
    }

    public function test_update_uses_authors_profile_even_when_admin_has_the_selected_contact(): void
    {
        $owner = User::factory()->create(['phone' => null]);
        $item = Item::factory()->for($owner)->draft()->create();
        Sanctum::actingAs(User::factory()->admin()->create(['phone' => '+375291234567']));
        $this->patchJson('/api/items/'.$item->id, ['contact_method' => 'phone'])
            ->assertUnprocessable()->assertJsonValidationErrors('contact_method');
        $this->assertSame($owner->id, $item->fresh()->user_id);
    }

    public function test_other_users_and_moderators_cannot_edit_delete_or_close_but_admin_can_edit(): void
    {
        $item = Item::factory()->withPhotos()->create();

        foreach ([User::factory()->create(), User::factory()->moderator()->create()] as $other) {
            Sanctum::actingAs($other);
            $this->patchJson('/api/items/'.$item->id, ['title' => 'Changed'])->assertForbidden();
            $this->deleteJson('/api/items/'.$item->id)->assertForbidden();
            $this->postJson('/api/items/'.$item->id.'/close', ['resolution' => 'other'])->assertForbidden();
        }

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->patchJson('/api/items/'.$item->id, ['title' => 'Admin edit'])->assertOk();
        $this->postJson('/api/items/'.$item->id.'/close', ['resolution' => 'other'])->assertForbidden();
        $this->assertSame('Admin edit', $item->fresh()->title);
    }

    #[DataProvider('nonEditableStatuses')]
    public function test_hidden_and_closed_cannot_republish_through_normal_patch(string $status): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->withPhotos()->create(['status' => $status]);
        Sanctum::actingAs($owner);
        $this->patchJson('/api/items/'.$item->id, ['status' => 'published'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson('/api/items/'.$item->id, ['title' => 'Hidden edit'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame($status, $item->fresh()->status->value);
    }

    public static function nonEditableStatuses(): array
    {
        return [['hidden'], ['closed']];
    }

    public function test_service_checks_current_locked_status_not_a_stale_bound_instance(): void
    {
        $item = Item::factory()->withPhotos()->create();
        Item::whereKey($item->id)->update(['status' => ItemStatus::Hidden->value]);

        try {
            app(ItemService::class)->update($item, ['status' => 'published']);
            $this->fail('A stale item cannot bypass moderation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->assertSame(ItemStatus::Hidden, $item->fresh()->status);
    }

    public function test_owner_can_close_published_and_draft_with_resolution_but_not_reopen(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        foreach ([Item::factory()->for($owner)->withPhotos()->create(), Item::factory()->for($owner)->draft()->create()] as $item) {
            $this->postJson('/api/items/'.$item->id.'/close', ['resolution' => 'returned'])
                ->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.resolution', 'returned');
            $this->assertSame(ItemResolution::Returned, $item->fresh()->resolution);
            $this->assertNotNull($item->fresh()->closed_at);
            $this->patchJson('/api/items/'.$item->id, ['status' => 'published'])->assertUnprocessable();
            $this->postJson('/api/items/'.$item->id.'/close', ['resolution' => 'other'])->assertForbidden();
        }
    }

    public function test_published_can_become_draft_without_hidden_republication_or_stale_published_at(): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->withPhotos()->create();
        Sanctum::actingAs($owner);
        $this->patchJson('/api/items/'.$item->id, ['status' => 'draft'])->assertOk();
        $this->assertNull($item->fresh()->published_at);
        $this->patchJson('/api/items/'.$item->id, ['status' => 'published'])->assertOk();
        $this->assertNotNull($item->fresh()->published_at);
    }

    public function test_remove_ids_must_be_distinct_and_belong_to_the_item(): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->withPhotos(2)->create();
        $ownPhoto = $item->photos()->firstOrFail();
        $foreign = Item::factory()->withPhotos()->create()->photos()->firstOrFail();
        Sanctum::actingAs($owner);
        $this->patchJson('/api/items/'.$item->id, ['remove_photo_ids' => [$ownPhoto->id, $ownPhoto->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('remove_photo_ids.0');
        $this->patchJson('/api/items/'.$item->id, ['remove_photo_ids' => [$foreign->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('remove_photo_ids.0');
        $this->assertSame(2, $item->photos()->count());
        Storage::disk(PhotoService::DISK)->assertExists([$ownPhoto->path, $foreign->path]);
    }

    public function test_published_cannot_remove_last_photo_or_exceed_five_total(): void
    {
        $owner = User::factory()->create();
        $single = Item::factory()->for($owner)->withPhotos()->create();
        $full = Item::factory()->for($owner)->withPhotos(5)->create();
        $pathsBefore = Storage::disk(PhotoService::DISK)->allFiles();
        Sanctum::actingAs($owner);
        $this->patchJson('/api/items/'.$single->id, ['remove_photo_ids' => $single->photos()->pluck('id')->all()])
            ->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->post('/api/items/'.$full->id, [
            '_method' => 'PATCH', 'photos' => [UploadedFile::fake()->image('sixth.png')],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->assertSame(5, $full->photos()->count());
        $this->assertSame($pathsBefore, Storage::disk(PhotoService::DISK)->allFiles());
    }

    public function test_photo_replacement_is_atomic_and_cover_is_first_remaining_photo(): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->withPhotos(2)->create();
        [$first, $second] = $item->photos()->get()->all();
        Sanctum::actingAs($owner);
        $response = $this->post('/api/items/'.$item->id, [
            '_method' => 'PATCH', 'remove_photo_ids' => [$first->id],
            'photos' => [UploadedFile::fake()->image('replacement.webp')],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(2, 'data.photos');
        $photos = $item->photos()->get();
        $this->assertSame($second->id, $photos->first()->id);
        $this->assertSame([0, 1], $photos->pluck('sort_order')->all());
        $this->assertSame(1, $photos->where('is_cover', true)->count());
        $this->assertTrue($photos->first()->is_cover);
        $response->assertJsonPath('data.photos.0.id', $second->id)->assertJsonPath('data.photos.0.is_cover', true);
        Storage::disk(PhotoService::DISK)->assertMissing($first->path);
        Storage::disk(PhotoService::DISK)->assertExists($second->path);
        $this->get('/api/photos/'.$first->id)->assertNotFound();
    }

    public function test_failed_create_rolls_back_database_and_compensates_all_staged_files(): void
    {
        $this->mock(MatchService::class)->shouldReceive('refreshAffected')->andThrow(new RuntimeException('private failure detail'));
        Sanctum::actingAs(User::factory()->create());
        $response = $this->post('/api/items', $this->data([
            'photos' => [UploadedFile::fake()->image('one.png'), UploadedFile::fake()->image('two.jpg')],
        ]), ['Accept' => 'application/json']);
        $response->assertStatus(500)->assertJsonStructure(['message', 'errors']);
        $this->assertStringNotContainsString('private failure detail', $response->getContent());
        $this->assertDatabaseCount('items', 0);
        $this->assertDatabaseCount('item_photos', 0);
        $this->assertSame([], Storage::disk(PhotoService::DISK)->allFiles());
    }

    public function test_failed_update_never_unlinks_old_photos_and_compensates_new_ones(): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->withPhotos()->create(['title' => 'Before']);
        $old = $item->photos()->firstOrFail();
        $this->mock(MatchService::class)->shouldReceive('refreshAffected')->andThrow(new RuntimeException('matcher failed'));
        Sanctum::actingAs($owner);
        $this->post('/api/items/'.$item->id, [
            '_method' => 'PATCH', 'title' => 'After', 'remove_photo_ids' => [$old->id],
            'photos' => [UploadedFile::fake()->image('new.png')],
        ], ['Accept' => 'application/json'])->assertStatus(500);
        $this->assertSame('Before', $item->fresh()->title);
        $this->assertDatabaseHas('item_photos', ['id' => $old->id]);
        Storage::disk(PhotoService::DISK)->assertExists($old->path);
        $this->assertSame([$old->path], Storage::disk(PhotoService::DISK)->allFiles());
    }

    public function test_validation_failure_during_staging_cleans_earlier_new_files_before_any_database_write(): void
    {
        $owner = User::factory()->create();

        try {
            app(ItemService::class)->create($owner, $this->data(), [
                UploadedFile::fake()->image('first.png'),
                UploadedFile::fake()->createWithContent('corrupt.png', 'not an image'),
            ]);
            $this->fail('A corrupt second upload must not leave the first staged file.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('photos', $exception->errors());
        }

        $this->assertDatabaseCount('items', 0);
        $this->assertDatabaseCount('item_photos', 0);
        $this->assertSame([], Storage::disk(PhotoService::DISK)->allFiles());
    }

    #[DataProvider('terminalCommands')]
    public function test_failed_close_or_delete_rolls_back_item_and_retains_all_old_photos(string $command): void
    {
        $item = Item::factory()->withPhotos()->create();
        $photo = $item->photos()->firstOrFail();
        $this->mock(MatchService::class)->shouldReceive('refreshAffected')->andThrow(new RuntimeException('matcher failed'));

        try {
            $command === 'close'
                ? app(ItemService::class)->close($item, ['resolution' => 'other'])
                : app(ItemService::class)->delete($item);
            $this->fail('Matcher failure must roll back the item command.');
        } catch (RuntimeException $exception) {
            $this->assertSame('matcher failed', $exception->getMessage());
        }

        $this->assertNotNull($item->fresh());
        $this->assertSame(ItemStatus::Published, $item->fresh()->status);
        $this->assertNull($item->fresh()->closed_at);
        $this->assertDatabaseHas('item_photos', ['id' => $photo->id]);
        Storage::disk(PhotoService::DISK)->assertExists($photo->path);
    }

    public static function terminalCommands(): array
    {
        return [['close'], ['delete']];
    }

    public function test_all_commands_refresh_matcher_with_current_state_inside_the_database_transaction(): void
    {
        $states = [];
        $this->mock(MatchService::class)->shouldReceive('refreshAffected')->times(4)
            ->andReturnUsing(function (Item $item) use (&$states): void {
                $this->assertGreaterThan(0, DB::transactionLevel());
                $states[] = [$item->status->value, $item->trashed()];
            });
        $owner = User::factory()->create();
        $service = app(ItemService::class);
        $item = $service->create($owner, $this->data(['status' => 'draft']));
        $item = $service->update($item, ['status' => 'published'], [UploadedFile::fake()->image('photo.png')]);
        $item = $service->close($item, ['resolution' => 'other']);
        $service->delete($item);
        $this->assertSame([
            ['draft', false], ['published', false], ['closed', false], ['closed', true],
        ], $states);
    }

    public function test_outer_transaction_rollback_after_nested_success_cleans_new_but_retains_old_files(): void
    {
        $item = Item::factory()->withPhotos()->create(['title' => 'Before']);
        $old = $item->photos()->firstOrFail();
        DB::beginTransaction();

        try {
            $updated = app(ItemService::class)->update($item, ['title' => 'Inside'], [UploadedFile::fake()->image('new.png')], [$old->id]);
            $new = $updated->photos->first();
            Storage::disk(PhotoService::DISK)->assertExists([$old->path, $new->path]);
        } finally {
            DB::rollBack();
        }

        $this->assertSame('Before', $item->fresh()->title);
        $this->assertDatabaseHas('item_photos', ['id' => $old->id]);
        Storage::disk(PhotoService::DISK)->assertExists($old->path);
        Storage::disk(PhotoService::DISK)->assertMissing($new->path);
    }

    public function test_after_commit_exception_does_not_mean_rollback_or_delete_committed_new_photo(): void
    {
        $item = Item::factory()->withPhotos()->create(['title' => 'Before']);
        $old = $item->photos()->firstOrFail();
        $this->mock(MatchService::class)->shouldReceive('refreshAffected')->andReturnUsing(static function (): void {
            DB::afterCommit(static fn () => throw new RuntimeException('after commit callback'));
        });

        try {
            app(ItemService::class)->update($item, ['title' => 'Committed'], [UploadedFile::fake()->image('new.png')], [$old->id]);
            $this->fail('The unrelated after-commit exception should be propagated.');
        } catch (RuntimeException $exception) {
            $this->assertSame('after commit callback', $exception->getMessage());
        }

        $this->assertSame('Committed', $item->fresh()->title);
        $this->assertDatabaseMissing('item_photos', ['id' => $old->id]);
        $new = $item->photos()->firstOrFail();
        Storage::disk(PhotoService::DISK)->assertExists($new->path);
    }

    public function test_after_commit_cleanup_failure_is_nonthrowing_and_cannot_turn_success_into_rollback(): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->withPhotos()->create(['title' => 'Before']);
        $old = $item->photos()->firstOrFail();
        $photoService = Mockery::mock(PhotoService::class)->makePartial();
        $photoService->shouldReceive('cleanupUnreferenced')->andThrow(new RuntimeException('storage unavailable'));
        $this->instance(PhotoService::class, $photoService);
        Sanctum::actingAs($owner);
        $this->post('/api/items/'.$item->id, [
            '_method' => 'PATCH', 'title' => 'Committed', 'remove_photo_ids' => [$old->id],
            'photos' => [UploadedFile::fake()->image('new.png')],
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('Committed', $item->fresh()->title);
        $this->assertDatabaseMissing('item_photos', ['id' => $old->id]);
        Storage::disk(PhotoService::DISK)->assertExists($item->photos()->firstOrFail()->path);
        // Safe orphan retention is preferable to corrupting committed data.
        Storage::disk(PhotoService::DISK)->assertExists($old->path);
    }

    public function test_soft_delete_retains_photo_history_and_files_but_denies_all_reads(): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->withPhotos()->create();
        $photo = $item->photos()->firstOrFail();
        Sanctum::actingAs($owner);
        $this->deleteJson('/api/items/'.$item->id)->assertNoContent();
        $this->assertSoftDeleted('items', ['id' => $item->id]);
        $this->assertDatabaseHas('item_photos', ['id' => $photo->id]);
        Storage::disk(PhotoService::DISK)->assertExists($photo->path);
        $this->getJson('/api/items/'.$item->id)->assertNotFound();
        $this->get('/api/photos/'.$photo->id)->assertNotFound();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->get('/api/photos/'.$photo->id)->assertNotFound();
    }

    public function test_private_item_read_masks_existence_except_owner_and_moderators(): void
    {
        $owner = User::factory()->create();
        $item = Item::factory()->for($owner)->hidden()->withPhotos()->create();
        $this->getJson('/api/items/'.$item->id)->assertNotFound();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/items/'.$item->id)->assertNotFound();

        foreach ([$owner, User::factory()->moderator()->create(), User::factory()->admin()->create()] as $viewer) {
            Sanctum::actingAs($viewer);
            $this->getJson('/api/items/'.$item->id)->assertOk()->assertJsonPath('data.status', 'hidden');
        }
    }

    public function test_contact_is_only_revealed_by_explicit_authenticated_nonowner_endpoint(): void
    {
        $owner = User::factory()->create(['email' => 'secret-contact@example.test', 'phone' => '+375291234567', 'telegram' => 'secret_telegram']);
        $item = Item::factory()->for($owner)->withPhotos()->create(['contact_method' => 'phone']);
        $photo = $item->photos()->firstOrFail();
        $this->assertPrivateJson($this->getJson('/api/items/'.$item->id)->assertOk()->getContent(), $owner, $photo);
        $this->assertPrivateJson($this->getJson('/api/items')->assertOk()->getContent(), $owner, $photo);
        Sanctum::actingAs(User::factory()->create());
        $response = $this->getJson('/api/items/'.$item->id.'/contact')->assertOk()
            ->assertExactJson(['data' => ['contact_method' => 'phone', 'value' => '+375291234567']]);
        $this->assertStringNotContainsString($owner->email, $response->getContent());
        $this->assertStringNotContainsString($owner->telegram, $response->getContent());
        Sanctum::actingAs($owner);
        $this->getJson('/api/items/'.$item->id.'/contact')->assertForbidden();
        $item->forceFill(['status' => ItemStatus::Hidden])->save();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/items/'.$item->id.'/contact')->assertNotFound();
    }

    private function data(array $overrides = []): array
    {
        return array_replace([
            'type' => 'lost', 'status' => 'published',
            'category_id' => Category::factory()->create()->id,
            'district_id' => District::factory()->create()->id,
            'metro_station_id' => null,
            'title' => 'Потерян чёрный кошелёк', 'description' => 'Кожаный кошелёк без документов.',
            'location_text' => 'Минск, возле остановки',
            'event_date' => CarbonImmutable::now('Europe/Minsk')->format('Y-m-d'),
            'contact_method' => 'email',
        ], $overrides);
    }

    private function assertPrivateJson(string $json, User $owner, ItemPhoto $photo): void
    {
        foreach (array_filter([$owner->email, $owner->phone, $owner->telegram, $photo->path, 'original-private.png']) as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }

        $this->assertStringNotContainsString('"path"', $json);
        $this->assertStringNotContainsString('"disk"', $json);
    }
}
