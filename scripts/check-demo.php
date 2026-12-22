<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Refuse seeding unless Laravel resolved the exact new database and storage tree.
$directory = realpath($argv[2]);
$root = realpath(__DIR__.'/../storage/demo');
$database = realpath($argv[1]);
if (! $directory || ! $root || dirname($directory) !== $root ||
    $database !== $directory.DIRECTORY_SEPARATOR.'demo.sqlite' ||
    ! $app->environment('local') || ! config('app.key') || ! config('minskfound.demo_password') ||
    config('database.default') !== 'sqlite' || config('database.connections.sqlite.url') ||
    realpath(config('database.connections.sqlite.database')) !== $database ||
    realpath(storage_path()) !== $directory || filesize($database) !== 0 ||
    DB::connection()->getDriverName() !== 'sqlite' ||
    realpath(DB::selectOne('PRAGMA database_list')->file) !== $database) {
    exit(1);
}
