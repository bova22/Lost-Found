<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
        self::assertEmpty(config('database.connections.sqlite.url'));
    }

    public function test_empty_board_still_offers_search_and_publication(): void
    {
        $this->get('/')->assertOk()->assertViewIs('frontend')
            ->assertSee('Бюро находок Минска')->assertSee('Подать объявление')
            ->assertSee('Объявлений пока нет');
    }
}
