<?php

namespace Tests\MySQL;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractionScenarios;
use Tests\TestCase;

class BackendIntegrationTest extends TestCase
{
    use InteractionScenarios, RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('1', getenv('MINSKFOUND_TEST_MYSQL'), 'Explicit opt-in required before migrate:fresh.');
        $this->assertSame('mysql', config('database.default'));
        $this->assertSame('minskfound_test', config('database.connections.mysql.database'), 'Never run destructive tests on minskfound.');
        $this->assertContains(config('database.connections.mysql.host'), ['127.0.0.1', 'localhost']);
    }

    #[Test]
    public function mysql_generated_unique_guards_and_fulltext_indexes_exist(): void
    {
        $this->assertStringContainsString('8.', DB::selectOne('SELECT VERSION() AS version')->version);
        $database = DB::connection()->getDatabaseName();
        $columns = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $database)->whereIn('COLUMN_NAME', ['active_marker', 'open_marker'])->pluck('EXTRA')->all();
        $this->assertCount(2, $columns);
        foreach ($columns as $extra) {
            $this->assertStringContainsString('GENERATED', $extra);
        }
        $index = DB::table('information_schema.STATISTICS')->where('TABLE_SCHEMA', $database)->where('TABLE_NAME', 'items')->where('INDEX_NAME', 'items_search_fulltext')->first();
        $this->assertNotNull($index);
        $this->assertSame('FULLTEXT', $index->INDEX_TYPE);
    }
}
