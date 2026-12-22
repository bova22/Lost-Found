<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Isolate both the user's demo media and concurrently running PHP processes.
        \Illuminate\Support\Facades\ParallelTesting::resolveTokenUsing(static fn () => getenv('TEST_TOKEN') ?: (string) getmypid());
        Storage::fake('item_photos');
        $this->withHeaders(['Accept' => 'application/json']);
    }
}
