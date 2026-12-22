<?php

namespace Tests\Concerns;

use App\Enums\ItemStatus;
use App\Enums\Role;
use App\Models\Favorite;
use App\Models\Item;
use App\Models\ItemMatch;
use App\Models\ItemPhoto;
use App\Models\ItemResponse;
use App\Models\ModerationLog;
use App\Models\Report;
use App\Models\User;
use App\Services\MatchService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

trait InteractionScenarios
{
    private function signIn(User $user): void
    {
        Sanctum::actingAs($user);
    }

    private function moderator(): User
    {
        return User::factory()->create(['role' => Role::Moderator]);
    }

    private function item(User $owner): Item
    {
        return Item::factory()->withPhotos()->create(['user_id' => $owner->id]);
    }

    #[Test]
    public function two_users_complete_publish_match_response_and_return(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $template = Item::factory()->make();
        // Persist only shared reference records; both forms use the same category/location.
        $category = \App\Models\Category::factory()->create(['slug' => 'keys']);
        $district = \App\Models\District::factory()->create();
        $data = ['title' => 'Ключи на синем кольце', 'description' => 'Связка ключей на синем кольце возле парка', 'category_id' => $category->id, 'district_id' => $district->id, 'event_date' => now()->subDay()->format('Y-m-d'), 'location_text' => 'Минск парк', 'contact_method' => 'email', 'color' => 'синий'];
        $this->signIn($one);
        $lost = $this->post('/api/items', $data + ['type' => 'lost', 'photos' => [UploadedFile::fake()->image('lost.png', 40, 40)]])->assertCreated()->json('data.id');
        $this->signIn($two);
        $found = $this->post('/api/items', $data + ['type' => 'found', 'photos' => [UploadedFile::fake()->image('found.png', 40, 40)]])->assertCreated()->json('data.id');
        $this->signIn($one);
        $match = $this->getJson('/api/items/'.$lost.'/matches')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame($found, $match['candidate_item_id']);
        $this->assertGreaterThanOrEqual(70, $match['score']);
        $this->assertNotEmpty($match['reasons']);
        $response = $this->postJson('/api/items/'.$found.'/responses', ['message' => 'Похоже, это мои ключи.'])->assertCreated()->json('data.id');
        $this->getJson('/api/me/responses?direction=outgoing')->assertOk()->assertJsonCount(1, 'data');
        $this->signIn($two);
        $this->getJson('/api/me/responses?direction=incoming')->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson('/api/responses/'.$response, ['status' => 'accepted'])->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->postJson('/api/items/'.$found.'/close', ['resolution' => 'returned'])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->signIn($one);
        $this->getJson('/api/items/'.$lost.'/matches')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/items/'.$lost.'/close', ['resolution' => 'owner_found'])->assertOk();
        $this->assertDatabaseHas('items', ['id' => $found, 'resolution' => 'returned']);
    }

    #[Test]
    public function duplicate_response_is_409_and_self_response_is_403(): void
    {
        $owner = User::factory()->create();
        $sender = User::factory()->create();
        $item = $this->item($owner);
        $this->signIn($owner);
        $this->postJson('/api/items/'.$item->id.'/responses', ['message' => 'Своё'])->assertForbidden();
        $this->signIn($sender);
        $this->postJson('/api/items/'.$item->id.'/responses', ['message' => 'Первый'])->assertCreated();
        $this->postJson('/api/items/'.$item->id.'/responses', ['message' => 'Повтор'])->assertStatus(409);
        $this->assertDatabaseCount('responses', 1);
    }

    #[Test]
    public function only_recipient_changes_response_status_and_terminal_status_is_final(): void
    {
        $owner = User::factory()->create();
        $sender = User::factory()->create();
        $item = $this->item($owner);
        $this->signIn($sender);
        $id = $this->postJson('/api/items/'.$item->id.'/responses', ['message' => 'Отклик'])->assertCreated()->json('data.id');
        $this->patchJson('/api/responses/'.$id, ['status' => 'accepted'])->assertForbidden();
        $this->signIn($owner);
        $this->patchJson('/api/responses/'.$id, ['status' => 'viewed'])->assertOk();
        $this->patchJson('/api/responses/'.$id, ['status' => 'accepted'])->assertOk();
        $this->patchJson('/api/responses/'.$id, ['status' => 'rejected'])->assertStatus(409);
        $this->assertDatabaseHas('responses', ['id' => $id, 'status' => 'accepted']);
    }

    #[Test]
    public function rejected_response_allows_a_new_response_without_erasing_history(): void
    {
        $owner = User::factory()->create();
        $sender = User::factory()->create();
        $item = $this->item($owner);
        $this->signIn($sender);
        $id = $this->postJson('/api/items/'.$item->id.'/responses', ['message' => 'Первый'])->assertCreated()->json('data.id');
        $this->signIn($owner);
        $this->patchJson('/api/responses/'.$id, ['status' => 'rejected'])->assertOk();
        $this->signIn($sender);
        $this->postJson('/api/items/'.$item->id.'/responses', ['message' => 'Новый'])->assertCreated();
        $this->assertDatabaseCount('responses', 2);
    }

    #[Test]
    public function incoming_and_outgoing_lists_do_not_show_other_users_responses(): void
    {
        $owner = User::factory()->create();
        $sender = User::factory()->create();
        $stranger = User::factory()->create();
        $item = $this->item($owner);
        ItemResponse::factory()->create(['item_id' => $item->id, 'responder_id' => $sender->id]);
        ItemResponse::factory()->create();
        $this->signIn($owner);
        $this->getJson('/api/me/responses?direction=incoming')->assertOk()->assertJsonCount(1, 'data');
        $this->signIn($sender);
        $this->getJson('/api/me/responses?direction=outgoing')->assertOk()->assertJsonCount(1, 'data');
        $this->signIn($stranger);
        $this->getJson('/api/me/responses?direction=incoming')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function favorite_add_remove_is_idempotent_and_only_visible_items_are_listed(): void
    {
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $item = $this->item($owner);
        $this->signIn($user);
        $this->postJson('/api/items/'.$item->id.'/favorite')->assertOk();
        $this->postJson('/api/items/'.$item->id.'/favorite')->assertOk();
        $this->assertDatabaseCount('favorites', 1);
        $this->getJson('/api/me/favorites')->assertOk()->assertJsonCount(1, 'data');
        $item->forceFill(['status' => ItemStatus::Hidden])->save();
        $this->getJson('/api/me/favorites')->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson('/api/items/'.$item->id.'/favorite')->assertNoContent();
        $this->deleteJson('/api/items/'.$item->id.'/favorite')->assertNoContent();
        $this->assertDatabaseCount('favorites', 0);
    }

    #[Test]
    public function duplicate_open_report_is_blocked_and_resolved_history_allows_new_report(): void
    {
        $owner = User::factory()->create();
        $reporter = User::factory()->create();
        $item = $this->item($owner);
        $this->signIn($reporter);
        $id = $this->postJson('/api/items/'.$item->id.'/reports', ['reason' => 'spam'])->assertCreated()->json('data.id');
        $this->postJson('/api/items/'.$item->id.'/reports', ['reason' => 'spam'])->assertStatus(409);
        $this->signIn($this->moderator());
        $this->patchJson('/api/moderation/reports/'.$id, ['status' => 'dismissed', 'moderator_note' => 'Жалоба не подтвердилась'])->assertOk();
        $this->signIn($reporter);
        $this->postJson('/api/items/'.$item->id.'/reports', ['reason' => 'other', 'comment' => 'Новый повод'])->assertCreated();
        $this->assertDatabaseCount('reports', 2);
        $this->assertDatabaseCount('moderation_logs', 1);
    }

    #[Test]
    public function moderator_decision_hides_card_and_persists_actor_timestamp_and_note(): void
    {
        $owner = User::factory()->create();
        $reporter = User::factory()->create();
        $moderator = $this->moderator();
        $item = $this->item($owner);
        $this->signIn($reporter);
        $id = $this->postJson('/api/items/'.$item->id.'/reports', ['reason' => 'spam'])->assertCreated()->json('data.id');
        $this->getJson('/api/moderation/reports')->assertForbidden();
        $this->signIn($moderator);
        $this->getJson('/api/moderation/reports')->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson('/api/moderation/reports/'.$id, ['status' => 'resolved', 'hide_item' => true])->assertUnprocessable();
        $this->patchJson('/api/moderation/reports/'.$id, ['status' => 'resolved', 'moderator_note' => 'Подтверждён спам', 'hide_item' => true])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->assertDatabaseHas('items', ['id' => $item->id, 'status' => 'hidden']);
        $report = Report::findOrFail($id);
        $this->assertSame($moderator->id, $report->moderator_id);
        $this->assertNotNull($report->resolved_at);
        $this->assertSame('Подтверждён спам', $report->moderator_note);
        $this->getJson('/api/moderation/logs')->assertOk()->assertJsonStructure(['data', 'meta', 'links' => ['first', 'last', 'prev', 'next']]);
    }

    #[Test]
    public function audit_failure_rolls_back_report_and_item_state_and_returns_safe_500(): void
    {
        $item = $this->item(User::factory()->create());
        $report = Report::factory()->create(['item_id' => $item->id]);
        $this->signIn($this->moderator());
        $dispatcher = ModerationLog::getEventDispatcher();
        ModerationLog::setEventDispatcher(clone $dispatcher);
        ModerationLog::creating(fn () => throw new RuntimeException('secret internal failure'));
        try {
            $response = $this->patchJson('/api/moderation/reports/'.$report->id, ['status' => 'resolved', 'moderator_note' => 'Проверка отката', 'hide_item' => true]);
            $response->assertStatus(500)->assertJsonStructure(['message', 'errors']);
            $this->assertStringNotContainsString('secret internal failure', $response->getContent());
            $this->assertDatabaseHas('items', ['id' => $item->id, 'status' => 'published']);
            $this->assertDatabaseHas('reports', ['id' => $report->id, 'status' => 'open']);
            $this->assertDatabaseCount('moderation_logs', 0);
        } finally {
            ModerationLog::setEventDispatcher($dispatcher);
        }
    }

    #[Test]
    public function hidden_media_contact_and_matches_are_not_disclosed_to_other_users(): void
    {
        $owner = User::factory()->create();
        $reader = User::factory()->create();
        $item = $this->item($owner);
        $photo = $item->photos()->firstOrFail();
        $this->signIn($reader);
        $this->get('/api/photos/'.$photo->id)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->getJson('/api/items/'.$item->id.'/contact')->assertOk();
        $item->forceFill(['status' => ItemStatus::Hidden])->save();
        app(MatchService::class)->refreshAffected($item);
        $this->getJson('/api/items/'.$item->id)->assertNotFound();
        $this->get('/api/photos/'.$photo->id)->assertNotFound();
        $this->getJson('/api/items/'.$item->id.'/contact')->assertNotFound();
        $this->getJson('/api/items/'.$item->id.'/matches')->assertForbidden();
        $this->signIn($owner);
        $this->get('/api/photos/'.$photo->id)->assertOk();
    }

    #[Test]
    public function restore_requires_note_and_hidden_status_then_republishes(): void
    {
        $item = $this->item(User::factory()->create());
        $item->forceFill(['status' => ItemStatus::Hidden])->save();
        $this->signIn($this->moderator());
        $this->postJson('/api/moderation/items/'.$item->id.'/restore')->assertUnprocessable();
        $this->postJson('/api/moderation/items/'.$item->id.'/restore', ['note' => 'Исправлено'])->assertOk()->assertJsonPath('data.status', 'published');
        $this->postJson('/api/moderation/items/'.$item->id.'/restore', ['note' => 'Повтор'])->assertStatus(409);
        $this->assertDatabaseCount('moderation_logs', 1);
    }

    #[Test]
    public function client_cannot_spoof_report_actor_or_moderation_actor(): void
    {
        $item = $this->item(User::factory()->create());
        $user = User::factory()->create();
        $this->signIn($user);
        $this->postJson('/api/items/'.$item->id.'/reports', ['reason' => 'spam', 'reporter_id' => 999])->assertUnprocessable();
        $id = $this->postJson('/api/items/'.$item->id.'/reports', ['reason' => 'spam'])->assertCreated()->json('data.id');
        $this->signIn($this->moderator());
        $this->patchJson('/api/moderation/reports/'.$id, ['status' => 'resolved', 'moderator_note' => 'Проверка', 'moderator_id' => $user->id])->assertUnprocessable();
        $this->assertDatabaseHas('reports', ['id' => $id, 'status' => 'open', 'moderator_id' => null]);
    }

    #[Test]
    public function administrator_has_moderation_but_cannot_close_someone_elses_item(): void
    {
        $item = $this->item(User::factory()->create());
        $admin = User::factory()->create(['role' => Role::Admin]);
        $this->signIn($admin);
        $this->getJson('/api/moderation/reports')->assertOk();
        $this->getJson('/api/moderation/metrics')->assertOk()->assertJsonStructure(['data' => ['published_total', 'match_share', 'response_share', 'median_first_response_seconds']]);
        $this->postJson('/api/items/'.$item->id.'/close', ['resolution' => 'returned'])->assertForbidden();
    }

    #[Test]
    public function common_resources_never_include_contact_values_password_hashes_or_file_paths(): void
    {
        $owner = User::factory()->create(['phone' => '+375 00 000 00 00', 'telegram' => 'private_contact']);
        $user = User::factory()->create();
        $item = $this->item($owner);
        $this->signIn($user);
        $this->postJson('/api/items/'.$item->id.'/favorite')->assertOk();
        $response = $this->postJson('/api/items/'.$item->id.'/responses', ['message' => 'Проверка'])->assertCreated();
        foreach ([$this->getJson('/api/items'), $this->getJson('/api/me/favorites'), $response, $this->getJson('/api/me/responses?direction=outgoing')] as $result) {
            foreach ([$owner->email, $owner->phone, $owner->telegram, $owner->password, $item->photos()->first()->path] as $secret) {
                $this->assertStringNotContainsString($secret, $result->getContent());
            }
        }
    }

    #[Test]
    public function response_and_report_message_limits_are_enforced_without_partial_records(): void
    {
        $item = $this->item(User::factory()->create());
        $this->signIn(User::factory()->create());
        $this->postJson('/api/items/'.$item->id.'/responses', ['message' => str_repeat('а', 1001)])->assertUnprocessable();
        $this->postJson('/api/items/'.$item->id.'/reports', ['reason' => 'other', 'comment' => str_repeat('а', 1001)])->assertUnprocessable();
        $this->assertDatabaseCount('responses', 0);
        $this->assertDatabaseCount('reports', 0);
    }

    #[Test]
    public function outgoing_history_masks_hidden_closed_and_deleted_item_details(): void
    {
        $owner = User::factory()->create();
        $sender = User::factory()->create();
        foreach (['hidden', 'closed', 'deleted'] as $state) {
            $item = $this->item($owner);
            $this->signIn($sender);
            $this->postJson('/api/items/'.$item->id.'/responses', ['message' => 'Сохраняется только история отклика'])->assertCreated();
            if ($state === 'deleted') {
                $item->delete();
            } else {
                $item->forceFill(['status' => $state])->save();
            }
            $row = collect($this->getJson('/api/me/responses?direction=outgoing')->assertOk()->json('data'))->firstWhere('item_id', $item->id);
            $this->assertNotNull($row);
            $this->assertNull($row['item']);
            $this->signIn($owner);
            $row = collect($this->getJson('/api/me/responses?direction=incoming')->assertOk()->json('data'))->firstWhere('item_id', $item->id);
            $this->assertNotNull($row);
            $state === 'deleted' ? $this->assertNull($row['item']) : $this->assertSame($item->id, $row['item']['id']);
        }
    }

    #[Test]
    public function deleted_report_target_cannot_be_falsely_audited_as_hidden(): void
    {
        $item = $this->item(User::factory()->create());
        $report = Report::factory()->create(['item_id' => $item->id]);
        $item->delete();
        $this->signIn($this->moderator());
        $this->patchJson('/api/moderation/reports/'.$report->id, ['status' => 'resolved', 'moderator_note' => 'Удалено автором', 'hide_item' => true])->assertStatus(409);
        $this->assertDatabaseCount('moderation_logs', 0);
        $this->patchJson('/api/moderation/reports/'.$report->id, ['status' => 'resolved', 'moderator_note' => 'Удалено автором'])->assertOk()->assertJsonPath('data.item', null);
        $this->assertDatabaseHas('moderation_logs', ['report_id' => $report->id, 'action' => 'report_resolved']);
    }

    #[Test]
    public function restore_rechecks_current_owner_contact_and_does_not_publish_invalid_item(): void
    {
        $owner = User::factory()->create(['phone' => '+375 00 000 00 00']);
        $item = Item::factory()->hidden()->withPhotos()->create(['user_id' => $owner->id, 'contact_method' => 'phone']);
        $this->signIn($owner);
        $this->patchJson('/api/me/profile', ['phone' => null, 'preferred_contact' => 'email'])->assertOk();
        $this->signIn($this->moderator());
        $this->postJson('/api/moderation/items/'.$item->id.'/restore', ['note' => 'Проверено'])->assertUnprocessable();
        $this->assertDatabaseHas('items', ['id' => $item->id, 'status' => 'hidden']);
        $this->assertDatabaseCount('moderation_logs', 0);
    }
}
