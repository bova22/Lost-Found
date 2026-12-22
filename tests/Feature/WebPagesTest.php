<?php

namespace Tests\Feature;

use App\Models\Favorite;
use App\Models\FeedbackMessage;
use App\Models\Item;
use App\Models\User;
use App\Services\MatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        self::assertTrue(app()->environment('testing'));
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
        self::assertEmpty(config('database.connections.sqlite.url'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Accept', 'text/html');
    }

    public function test_layout_assets_and_public_routes_render_without_javascript(): void
    {
        foreach (['/', '/about', '/safety', '/feedback', '/statistics', '/statistics/districts',
            '/login', '/register', '/forgot-password', '/reset-password'] as $path) {
            $this->get($path)->assertOk()->assertSee('frontend/css/styles.css')
                ->assertSee('frontend/js/app.js')->assertSee('id="theme"', false);
        }
        $this->get('/statistics/unknown')->assertNotFound();
        $this->get('/nonexistent')->assertNotFound();
    }

    public function test_catalog_pagination_preserves_filters_and_excludes_private_items(): void
    {
        Item::factory()->lost()->count(13)->create(['title' => 'Зонтик']);
        Item::factory()->found()->create(['title' => 'Зонтик чужого типа']);
        Item::factory()->lost()->hidden()->create(['title' => 'Зонтик скрытый']);
        Item::factory()->lost()->draft()->create(['title' => 'Зонтик черновик']);
        Item::factory()->lost()->closed()->create(['title' => 'Зонтик закрытый']);

        $first = $this->get('/catalog?type=lost&q=Зонтик')->assertOk()
            ->assertDontSee('Зонтик чужого типа')->assertDontSee('Зонтик скрытый')
            ->assertDontSee('Зонтик черновик')->assertDontSee('Зонтик закрытый');
        $page = $first->viewData('items');
        self::assertCount(12, $page);
        self::assertSame(13, $page->total());
        self::assertStringContainsString('type=lost', $page->nextPageUrl());
        self::assertStringContainsString('q=', $page->nextPageUrl());
        $first->assertSee($page->nextPageUrl());
        $second = $this->get($page->nextPageUrl())->assertOk()->viewData('items');
        self::assertCount(1, $second);
        self::assertFalse($page->pluck('id')->contains($second->first()->id));
    }

    public function test_catalog_rejects_reversed_dates(): void
    {
        $this->from('/catalog')->get('/catalog?date_from=2026-03-02&date_to=2026-03-01')
            ->assertRedirect('/catalog')->assertSessionHasErrors('date_to');
    }

    public function test_gallery_escapes_titles_and_never_renders_private_fields(): void
    {
        $item = Item::factory()->withPhotos(2)->create(['title' => '<em>Часы</em>']);
        $view = $this->get('/items/'.$item->id)->assertOk()->assertSee($item->title)
            ->assertDontSee($item->title, false)->assertDontSee($item->user->email)
            ->assertDontSee('data-contact=', false)->assertSee('Войти для связи');
        foreach ($item->photos as $photo) {
            $view->assertSee('/api/photos/'.$photo->id)->assertDontSee($photo->path);
        }
        $this->actingAs(User::factory()->create())->get('/items/'.$item->id)
            ->assertOk()->assertSee('data-contact=', false)->assertDontSee($item->user->email);
    }

    public function test_matches_require_source_ownership_and_visible_candidates(): void
    {
        $source = Item::factory()->lost()->create(['title' => 'Мой рюкзак']);
        $candidate = Item::factory()->found()->create([
            'title' => 'Похожий рюкзак', 'event_date' => $source->event_date,
            'category_id' => $source->category_id, 'district_id' => $source->district_id,
        ]);
        app(MatchService::class)->recalculate($source);
        $url = '/matches/'.$source->id;
        $this->get($url)->assertRedirect('/login');
        $this->actingAs($candidate->user)->get($url)->assertForbidden();
        $this->actingAs($source->user)->get($url)->assertOk()->assertSee('Одинаковая категория')
            ->assertSee($candidate->title)->assertDontSee($candidate->user->email);
        $this->get('/matches')->assertOk()->assertSee($candidate->title);
        $candidate->delete();
        $this->get($url)->assertOk()->assertDontSee($candidate->title);
    }

    public function test_private_pages_return_users_to_the_right_form_after_authentication(): void
    {
        foreach (['/profile', '/favorites', '/matches', '/create?type=found'] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
        $this->actingAs(User::factory()->create())->get('/account/start')->assertRedirect('/create?type=found');
        $this->get('/create?type=found')->assertOk()->assertSee('value="found" checked', false);
        $this->withSession(['url.intended' => 'https://example.test/other'])->get('/account/start')->assertRedirect('/profile');
    }

    public function test_favorites_and_drafts_do_not_leak_between_accounts(): void
    {
        $private = Item::factory()->draft()->create(['title' => 'Личный черновик']);
        $saved = Item::factory()->create(['title' => 'Личная подборка']);
        Favorite::forceCreate(['user_id' => $private->user_id, 'item_id' => $saved->id]);
        $this->get('/items/'.$private->id)->assertNotFound();
        $this->actingAs($saved->user)->get('/favorites')->assertOk()->assertDontSee($saved->title);
        $this->get('/items/'.$private->id)->assertNotFound();
        $this->actingAs($private->user)->get('/profile')->assertOk()->assertSee($private->title);
        $this->get('/items/'.$private->id)->assertOk()->assertSee($private->title);
        $this->get('/favorites')->assertOk()->assertSee($saved->title);
        $saved->delete();
        $this->get('/favorites')->assertDontSee($saved->title);
    }

    public function test_statistics_reconcile_with_the_public_catalog_including_metro_only(): void
    {
        Item::factory()->lost()->atMetro()->create();
        Item::factory()->found()->count(2)->create();
        Item::factory()->hidden()->create();
        Item::factory()->draft()->create();
        Item::factory()->closed()->create();
        Item::factory()->create()->delete();
        foreach (['/statistics', '/statistics/districts'] as $path) {
            $rows = $this->get($path)->assertOk()->viewData('rows');
            self::assertSame(3, $rows->sum('total'));
            self::assertSame(1, $rows->sum('lost'));
            self::assertSame(2, $rows->sum('found'));
        }
        $this->get('/statistics/districts')->assertSee('Указано только метро');
    }

    public function test_feedback_validates_before_saving_and_preserves_input(): void
    {
        $this->post('/feedback', ['email' => 'wrong', 'topic' => 'admin', 'message' => 'мало'])
            ->assertRedirect('/feedback')->assertSessionHasErrors(['name', 'email', 'topic', 'message']);
        $this->get('/feedback')->assertOk()->assertSee('мало')->assertSee('Выберите тему из списка.');
        $this->post('/feedback', ['name' => ['x'], 'email' => ['x'], 'message' => ['x']])
            ->assertSessionHasErrors(['name', 'email', 'message']);
        $this->get('/feedback')->assertOk();
        $this->assertDatabaseCount('feedback_messages', 0);
    }

    public function test_feedback_is_saved_once_and_readable_only_by_admin_as_escaped_text(): void
    {
        $form = ['name' => 'Ирина', 'email' => 'example@example.test', 'topic' => 'idea', 'message' => '<b>Добавьте подсказку</b>'];
        $this->post('/feedback', $form + ['id' => 999])->assertRedirect('/feedback')->assertSessionHas('sent');
        $this->get('/feedback')->assertSee('Обращение сохранено');
        $this->get('/feedback')->assertDontSee('Обращение сохранено');
        $this->assertDatabaseHas('feedback_messages', $form);
        self::assertNotSame(999, FeedbackMessage::sole()->id);
        $this->get('/admin/feedback')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/admin/feedback')->assertForbidden();
        $this->actingAs(User::factory()->moderator()->create())->get('/admin/feedback')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/admin/feedback')
            ->assertOk()->assertSee($form['message'])->assertDontSee($form['message'], false);
        $this->get('/')->assertDontSee($form['email']);
    }

    public function test_feedback_has_a_limit_to_prevent_repeated_submissions(): void
    {
        $form = ['name' => 'Ирина', 'email' => 'test@example.test', 'topic' => 'question', 'message' => 'Как поменять тему?'];
        for ($i = 0; $i < 5; $i++) {
            $this->post('/feedback', $form)->assertRedirect('/feedback');
        }
        $this->post('/feedback', $form)->assertTooManyRequests();
        $this->assertDatabaseCount('feedback_messages', 5);
    }
}
