<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\District;
use App\Models\User;
use App\Services\PhotoService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class BenchmarkCatalog extends Command
{
    protected $signature = 'minskfound:benchmark {--rows=10000 : Number of synthetic published announcements}';
    protected $description = 'Проверить каталог на 10 000 записей в отдельной тестовой MySQL БД; изменения откатываются.';

    public function handle(Kernel $kernel, PhotoService $photoService): int
    {
        if (! app()->environment('testing') || config('database.default') !== 'mysql' || DB::connection()->getDatabaseName() !== 'minskfound_test' || getenv('MINSKFOUND_TEST_MYSQL') !== '1') {
            $this->error('Benchmark разрешён только с явным testing opt-in в MySQL базе minskfound_test.');
            return self::FAILURE;
        }
        $rows = filter_var($this->option('rows'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 10000, 'max_range' => 50000]]);
        if (! $rows) {
            $this->error('Допустимо от 10 000 до 50 000 записей.');
            return self::INVALID;
        }
        // Separate physical media root: never share the demo database's files.
        config(['filesystems.disks.item_photos.root' => storage_path('framework/benchmark/'.Str::uuid())]);
        Storage::forgetDisk('item_photos');
        $disk = Storage::disk('item_photos');
        $files = [];
        $results = [];
        $successful = false;
        DB::beginTransaction();
        try {
            $user = User::factory()->create(['email' => 'benchmark-'.Str::uuid().'@example.test']);
            $category = Category::factory()->create(['slug' => 'benchmark-'.Str::uuid()]);
            $district = District::factory()->create(['slug' => 'benchmark-'.Str::uuid()]);
            $now = now()->format('Y-m-d H:i:s');
            $batch = [];
            for ($i = 0; $i < $rows; $i++) {
                $batch[] = ['user_id' => $user->id, 'category_id' => $category->id, 'district_id' => $district->id, 'type' => $i % 2 ? 'found' : 'lost', 'status' => 'published', 'title' => 'Ключи MinskFound '.$i, 'description' => 'Синтетические ключи для проверки поиска, фильтров и производительности каталога.', 'location_text' => 'Минск парк', 'event_date' => now()->subDay()->format('Y-m-d'), 'contact_method' => 'email', 'color' => $i % 2 ? 'синий' : 'чёрный', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now];
                if (count($batch) === 500) {
                    DB::table('items')->insert($batch);
                    $batch = [];
                }
            }
            if ($batch) { DB::table('items')->insert($batch); }
            $image = imagecreatetruecolor(32, 32);
            imagefill($image, 0, 0, imagecolorallocate($image, 30, 120, 160));
            ob_start(); imagewebp($image, null, 70); $bytes = ob_get_clean(); imagedestroy($image);
            $photoBatch = [];
            foreach (DB::table('items')->where('user_id', $user->id)->pluck('id') as $id) {
                $path = Str::uuid().'.webp';
                $disk->put($path, $bytes);
                $files[] = $path;
                $photoBatch[] = ['item_id' => $id, 'disk' => 'item_photos', 'path' => $path, 'mime_type' => 'image/webp', 'size_bytes' => strlen($bytes), 'width' => 32, 'height' => 32, 'sort_order' => 0, 'is_cover' => true, 'created_at' => $now, 'updated_at' => $now];
                if (count($photoBatch) === 500) { DB::table('item_photos')->insert($photoBatch); $photoBatch = []; }
            }
            if ($photoBatch) { DB::table('item_photos')->insert($photoBatch); }
            $cases = [
                'catalog' => [],
                'combined_filters' => ['type' => 'lost', 'category_id' => $category->id, 'district_id' => $district->id, 'has_photo' => 1],
                'fulltext' => ['q' => 'ключи', 'sort' => 'relevance'],
            ];
            foreach ($cases as $label => $query) {
                $times = [];
                for ($run = 0; $run < 4; $run++) {
                    $request = Request::create('/api/items?'.http_build_query($query), 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
                    $start = hrtime(true);
                    $response = $kernel->handle($request);
                    $elapsed = (hrtime(true) - $start) / 1000000;
                    if ($response->getStatusCode() !== 200 || count(json_decode($response->getContent(), true)['data'] ?? []) > 12) {
                        throw new \RuntimeException('Benchmark API failed.');
                    }
                    $kernel->terminate($request, $response);
                    if ($run > 0) { $times[] = round($elapsed, 2); }
                }
                $results[$label] = ['samples_ms' => $times, 'max_ms' => max($times), 'under_2000_ms' => max($times) <= 2000, 'under_500_ms_target' => max($times) <= 500];
            }
            $successful = ! in_array(false, array_column($results, 'under_2000_ms'), true);
        } catch (Throwable $exception) {
            $this->error('Benchmark не завершён: '.get_class($exception));
        } finally {
            DB::rollBack();
            $photoService->cleanupUnreferenced($files);
        }
        $this->line(json_encode(['database' => 'minskfound_test', 'synthetic_announcements' => $rows, 'warmup_requests' => 1, 'measured_requests_per_case' => 3, 'results' => $results, 'passed' => $successful, 'database_changes' => 'rolled_back', 'media' => 'isolated temporary root; own files cleaned'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        return $successful ? self::SUCCESS : self::FAILURE;
    }
}
