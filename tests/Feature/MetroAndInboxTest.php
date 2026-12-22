<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\ItemResponse;
use App\Models\MetroStation;
use App\Models\User;
use App\Services\MatchService;
use App\Services\ResponseService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MetroAndInboxTest extends TestCase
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

    public function test_metro_plot_covers_all_active_reference_points_exactly_once(): void
    {
        $this->get('/metro')->assertOk()->assertSee('Список станций пока пуст');
        $this->seed(ReferenceDataSeeder::class);
        $response = $this->get('/metro')->assertOk();
        $stations = MetroStation::active()->get();
        self::assertSame($stations->count(), substr_count($response->getContent(), 'data-station="'));
        foreach ($stations as $station) {
            self::assertArrayHasKey($station->slug, config("metro.{$station->line}.points"));
            $response->assertSee('data-station="'.$station->id.'"', false);
        }
    }

    public function test_metro_counts_only_visible_items_and_links_to_the_filtered_catalog(): void
    {
        $station = MetroStation::factory()->create(['slug' => 'vostok']);
        $at = ['metro_station_id' => $station->id];
        Item::factory()->lost()->create($at + ['title' => 'Потерянный брелок']);
        $found = Item::factory()->found()->create($at + ['title' => 'Синий кошелёк']);
        Item::factory()->found()->draft()->create($at);
        Item::factory()->found()->hidden()->create($at);
        Item::factory()->found()->closed()->create($at);
        Item::factory()->found()->create($at)->delete();
        Item::factory()->found()->create();
        $all = $this->actingAs($found->user)->get('/metro')->assertOk();
        self::assertEquals(2, $all->viewData('selected')->total);
        $view = $this->get('/metro?type=found&station='.$station->id)->assertOk()
            ->assertSee($found->title)->assertDontSee('Потерянный брелок')
            ->assertSee(route('catalog', $at + ['type' => 'found']))
            ->assertSee(route('items.create', ['station' => $station->id]));
        self::assertEquals(1, $view->viewData('selected')->total);
        $this->get('/create?station='.$station->id)->assertSee('value="'.$station->id.'" selected', false);
    }

    public function test_metro_rejects_bad_filters_and_handles_empty_stations(): void
    {
        $inactive = MetroStation::factory()->inactive()->create();
        $station = MetroStation::factory()->create(['slug' => 'nemiga', 'line' => 'avtozavodskaya']);
        $this->get('/metro?station='.$station->id)->assertOk()->assertSee('Здесь пока пусто');
        $this->get('/metro?station='.$inactive->id)->assertNotFound();
        $this->get('/metro?station='.$station->id.'x')->assertNotFound();
        $this->get('/metro?type=private')->assertNotFound();
        $this->get('/metro?type[]=lost')->assertNotFound();
    }

    public function test_comparison_checks_both_source_ownership_and_pair_membership(): void
    {
        $source = Item::factory()->lost()->create();
        $candidate = Item::factory()->found()->create([
            'category_id' => $source->category_id, 'event_date' => $source->event_date,
        ]);
        $another = Item::factory()->lost()->create(['user_id' => $source->user_id]);
        $matcher = app(MatchService::class);
        $pair = $matcher->recalculate($source)->sole();
        $url = route('compare', [$source, $pair]);
        $this->get($url)->assertRedirect('/login');
        $this->actingAs($candidate->user)->get($url)->assertForbidden();
        $this->actingAs($source->user)->get(route('compare', [$another, $pair]))->assertNotFound();
        $this->get($url)->assertOk()->assertSee($source->title)->assertSee($candidate->title)
            ->assertSee('Одинаковая категория')->assertSee((string) (float) $pair->score)
            ->assertDontSee($candidate->user->email);
        $matcher->dismiss($pair);
        $this->get($url)->assertNotFound();
        $this->get('/matches')->assertDontSee($url);
    }

    public function test_comparison_cannot_show_a_newly_hidden_listing(): void
    {
        $source = Item::factory()->lost()->create();
        $candidate = Item::factory()->found()->create([
            'category_id' => $source->category_id, 'event_date' => $source->event_date,
        ]);
        $pair = app(MatchService::class)->recalculate($source)->sole();
        $candidate->forceFill(['status' => ItemStatus::Hidden])->save();
        $this->actingAs($source->user)->get(route('compare', [$source, $pair]))
            ->assertNotFound()->assertDontSee($candidate->title);
    }

    public function test_incoming_and_sent_messages_are_isolated_and_escaped(): void
    {
        $reply = ItemResponse::factory()->create(['message' => '<b>Знаю скрытую примету</b>']);
        $owner = $reply->item->user;
        $sender = $reply->responder;
        $this->get('/responses')->assertRedirect('/login');
        $this->get('/responses/unread')->assertRedirect('/login');
        $this->actingAs($owner)->get('/responses')->assertOk()->assertSee($reply->message)
            ->assertDontSee($reply->message, false)->assertDontSee($sender->email)->assertSee('Принять');
        $this->get('/responses?direction=outgoing')->assertDontSee($reply->message);
        $this->actingAs($sender)->get('/responses?direction=outgoing')->assertOk()
            ->assertSee($reply->message)->assertDontSee('Принять')->assertDontSee($owner->email);
        $this->get('/responses')->assertDontSee($reply->message);
        $this->actingAs(User::factory()->admin()->create())->get('/responses')->assertDontSee($reply->message);
        $this->get('/responses?item='.$reply->item_id)->assertNotFound();
        $this->get('/responses/unread')->assertContent('0');
        $this->get('/responses?direction=all')->assertNotFound();
        $this->get('/responses?status[]=new')->assertNotFound();
    }

    public function test_unread_indicator_tracks_only_new_messages_on_open_listings(): void
    {
        $reply = ItemResponse::factory()->create();
        $owner = $reply->item->user;
        $closed = Item::factory()->closed()->create(['user_id' => $owner->id]);
        ItemResponse::factory()->create(['item_id' => $closed->id]);
        ItemResponse::factory()->viewed()->create(['item_id' => $reply->item_id]);
        $this->actingAs($owner)->get('/responses/unread')->assertOk()->assertContent('1');
        $this->get('/profile')->assertSee('Отклики, новых 1');
        app(ResponseService::class)->update($owner, $reply, 'viewed');
        $this->get('/responses/unread')->assertContent('0');
        app(ResponseService::class)->update($owner, $reply, 'accepted');
        $this->get('/responses?status=accepted')->assertSee('Вещь возвращена');
        self::assertSame(ItemStatus::Published, $reply->item->fresh()->status);
    }

    public function test_unavailable_parent_is_redacted_even_on_a_previously_bookmarked_page(): void
    {
        $reply = ItemResponse::factory()->create();
        $item = $reply->item;
        $url = '/responses?direction=outgoing&item='.$item->id;
        $this->actingAs($reply->responder)->get($url)->assertSee($item->title);
        $item->forceFill(['status' => ItemStatus::Closed])->save();
        $this->get($url)->assertOk()->assertSee('Объявление недоступно')->assertSee($reply->message)
            ->assertDontSee($item->title)->assertDontSee(route('items.show', $item));
        $item->delete();
        $this->get($url)->assertOk()->assertSee($reply->message)->assertDontSee($item->title);
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    }

    public function test_inbox_pagination_keeps_the_direction_item_and_status(): void
    {
        $item = Item::factory()->create();
        ItemResponse::factory()->count(13)->create(['item_id' => $item->id]);
        ItemResponse::factory()->rejected()->create(['item_id' => $item->id]);
        $view = $this->actingAs($item->user)->get('/responses?status=new&item='.$item->id)->assertOk();
        $first = $view->viewData('responses');
        self::assertSame(13, $first->total());
        self::assertCount(12, $first);
        $this->get($first->nextPageUrl())->assertOk()->assertViewHas('responses',
            fn ($page) => $page->count() === 1 && $page->total() === 13);
    }

    public function test_send_button_returns_only_after_a_rejection(): void
    {
        $reply = ItemResponse::factory()->create();
        $url = route('items.show', $reply->item);
        $this->actingAs($reply->responder)->get($url)->assertSee('Мой отклик')->assertDontSee('Отправить отклик');
        app(ResponseService::class)->update($reply->item->user, $reply, 'rejected');
        $this->get($url)->assertSee('Отправить отклик');
        $this->actingAs($reply->item->user)->get($url)->assertDontSee('Отправить отклик')->assertSee('Отклики (1)');
    }
}
