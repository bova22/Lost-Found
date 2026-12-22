<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Models\Category;
use App\Models\District;
use App\Models\Item;
use App\Models\ItemPhoto;
use App\Models\User;
use App\Services\MatchService;
use App\Services\PhotoService;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PhotosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(PhotoService::DISK);
        $this->mock(MatchService::class)->shouldReceive('refreshAffected')->andReturnNull()->byDefault();
    }

    public function test_public_photo_response_is_webp_nosniff_and_private_no_store(): void
    {
        $photo = Item::factory()->withPhotos()->create()->photos()->firstOrFail();
        $response = $this->get('/api/photos/'.$photo->id)->assertOk()
            ->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
        $cache = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cache);
        $this->assertStringContainsString('no-store', $cache);
        $bytes = $response->streamedContent();
        $this->assertSame('RIFF', substr($bytes, 0, 4));
        $this->assertSame('WEBP', substr($bytes, 8, 4));
        $this->assertSame(Storage::disk(PhotoService::DISK)->get($photo->path), $bytes);
    }

    #[DataProvider('privateStatuses')]
    public function test_nonpublic_photos_only_allow_owner_admin_and_moderator(string $status): void
    {
        $owner = User::factory()->create();
        $photo = Item::factory()->for($owner)->withPhotos()->create(['status' => $status])->photos()->firstOrFail();
        $this->get('/api/photos/'.$photo->id)->assertNotFound();
        Sanctum::actingAs(User::factory()->create());
        $this->get('/api/photos/'.$photo->id)->assertNotFound();

        foreach ([$owner, User::factory()->moderator()->create(), User::factory()->admin()->create()] as $viewer) {
            Sanctum::actingAs($viewer);
            $this->get('/api/photos/'.$photo->id)->assertOk()->assertHeader('Content-Type', 'image/webp');
        }
    }

    public static function privateStatuses(): array
    {
        return [['draft'], ['hidden'], ['closed']];
    }

    public function test_same_previously_public_url_is_denied_immediately_after_hide_and_soft_delete(): void
    {
        $item = Item::factory()->withPhotos()->create();
        $photo = $item->photos()->firstOrFail();
        $url = '/api/photos/'.$photo->id;
        $this->get($url)->assertOk();
        $item->forceFill(['status' => ItemStatus::Hidden])->save();
        $this->get($url)->assertNotFound();
        Sanctum::actingAs($item->user);
        $this->get($url)->assertOk();
        $item->delete();
        $this->get($url)->assertNotFound();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->get($url)->assertNotFound();
        Storage::disk(PhotoService::DISK)->assertExists($photo->path);
    }

    public function test_missing_file_missing_photo_and_non_uuid_or_foreign_disk_paths_are_404(): void
    {
        $photo = Item::factory()->withPhotos()->create()->photos()->firstOrFail();
        Storage::disk(PhotoService::DISK)->delete($photo->path);
        $this->get('/api/photos/'.$photo->id)->assertNotFound();
        $this->get('/api/photos/999999')->assertNotFound();
        $photo->forceFill(['path' => '../secret.webp'])->save();
        $this->get('/api/photos/'.$photo->id)->assertNotFound();
        $photo->forceFill(['path' => Str::uuid().'.webp', 'disk' => 'public'])->save();
        $this->get('/api/photos/'.$photo->id)->assertNotFound();
    }

    #[DataProvider('validFormats')]
    public function test_supported_formats_are_always_reencoded_under_private_uuid_webp_names(string $extension): void
    {
        $metadata = app(PhotoService::class)->store(UploadedFile::fake()->image('personal-name.'.$extension, 640, 480));
        $this->assertSame(PhotoService::DISK, $metadata['disk']);
        $this->assertSame('image/webp', $metadata['mime_type']);
        $this->assertMatchesRegularExpression('/\A[0-9a-f-]{36}\.webp\z/', $metadata['path']);
        $this->assertStringNotContainsString('personal-name', $metadata['path']);
        $bytes = Storage::disk(PhotoService::DISK)->get($metadata['path']);
        $this->assertSame(strlen($bytes), $metadata['size_bytes']);
        $this->assertSame('image/webp', getimagesizefromstring($bytes)['mime']);
        $this->assertSame(640, $metadata['width']);
        $this->assertSame(480, $metadata['height']);
        // Do not assert POSIX visibility bits on Windows: the private disk root
        // and authenticated proxy are the actual privacy boundary.
        $this->assertFalse(is_file(public_path('storage/'.$metadata['path'])));
    }

    public static function validFormats(): array
    {
        return [['jpg'], ['jpeg'], ['png'], ['webp']];
    }

    public function test_thumbnail_is_bounded_at_1600_without_upscaling_small_images(): void
    {
        $service = app(PhotoService::class);
        $large = $service->store(UploadedFile::fake()->image('large.png', 2400, 1800));
        $small = $service->store(UploadedFile::fake()->image('small.png', 200, 150));
        $this->assertSame([1600, 1200], [$large['width'], $large['height']]);
        $this->assertSame([200, 150], [$small['width'], $small['height']]);
    }

    public function test_jpeg_exif_gps_and_appended_payload_are_not_retained_in_webp(): void
    {
        $source = UploadedFile::fake()->image('source.jpg', 100, 100);
        $jpeg = file_get_contents($source->getRealPath());
        $secret = 'GPS-PRIVATE-SERIAL-12345';
        $exif = "Exif\0\0II\x2a\0\x08\0\0\0\0\0\0\0\0\0".$secret;
        $jpeg = substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        $jpeg .= '<?php private_payload(); ?>';
        $metadata = app(PhotoService::class)->store(UploadedFile::fake()->createWithContent('gps-personal.jpg', $jpeg));
        $bytes = Storage::disk(PhotoService::DISK)->get($metadata['path']);
        $this->assertStringNotContainsString('Exif', $bytes);
        $this->assertStringNotContainsString($secret, $bytes);
        $this->assertStringNotContainsString('private_payload', $bytes);
        $this->assertSame('image/webp', getimagesizefromstring($bytes)['mime']);
    }

    public function test_transparent_png_is_reencoded_without_exposing_ancillary_or_appended_data(): void
    {
        $image = imagecreatetruecolor(20, 20);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 5, 5, 15, 15, imagecolorallocatealpha($image, 255, 0, 0, 0));
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        $metadata = app(PhotoService::class)->store(UploadedFile::fake()->createWithContent('transparent.png', $png.'secret-location-payload'));
        $bytes = Storage::disk(PhotoService::DISK)->get($metadata['path']);
        $this->assertStringNotContainsString('secret-location-payload', $bytes);
        $decoded = imagecreatefromstring($bytes);
        $rgba = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
        $this->assertGreaterThan(100, $rgba['alpha']);
        imagedestroy($decoded);
    }

    #[DataProvider('invalidUploads')]
    public function test_unsupported_extension_spoofed_mime_and_corrupt_bytes_are_rejected(string $kind): void
    {
        $file = match ($kind) {
            'gif' => UploadedFile::fake()->image('animated.gif'),
            'svg' => UploadedFile::fake()->createWithContent('image.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>bad()</script></svg>'),
            'php extension' => UploadedFile::fake()->createWithContent('image.php', $this->imageBytes('source.jpg')),
            'php masquerade' => UploadedFile::fake()->createWithContent('image.png', '<?php echo "payload"; ?>'),
            'mismatch' => UploadedFile::fake()->createWithContent('image.jpg', $this->imageBytes('source.png')),
            'empty' => UploadedFile::fake()->createWithContent('image.png', ''),
        };
        Sanctum::actingAs(User::factory()->create());
        $this->post('/api/items', $this->data(['photos' => [$file]]), ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('items', 0);
        $this->assertSame([], Storage::disk(PhotoService::DISK)->allFiles());
    }

    public static function invalidUploads(): array
    {
        return [['gif'], ['svg'], ['php extension'], ['php masquerade'], ['mismatch'], ['empty']];
    }

    public function test_upload_size_dimension_and_array_count_limits_are_enforced(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->post('/api/items', $this->data([
            'photos' => [UploadedFile::fake()->image('large.jpg')->size(5121)],
        ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('photos.0');
        $this->post('/api/items', $this->data([
            'photos' => [UploadedFile::fake()->image('wide.png', 6001, 1)],
        ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('photos.0');
        $this->post('/api/items', $this->data([
            'photos' => array_map(static fn ($i) => UploadedFile::fake()->image('photo'.$i.'.png'), range(1, 6)),
        ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->assertDatabaseCount('items', 0);
        $this->assertSame([], Storage::disk(PhotoService::DISK)->allFiles());
    }

    public function test_service_rechecks_dimensions_before_decode_even_without_request_validation(): void
    {
        try {
            app(PhotoService::class)->store(UploadedFile::fake()->image('too-wide.png', 6001, 1));
            $this->fail('Service must enforce raw header dimensions.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('photos', $exception->errors());
        }

        $this->assertSame([], Storage::disk(PhotoService::DISK)->allFiles());
    }

    public function test_decode_memory_preflight_rejects_large_headers_without_attempting_large_allocation(): void
    {
        $previous = ini_get('memory_limit');
        ini_set('memory_limit', '128M');
        // A PNG header alone is sufficient for getimagesize(). No 16MP image is
        // allocated by the fixture or decoder: memory rejection occurs first.
        $ihdr = pack('NNCCCCC', 4000, 4000, 8, 2, 0, 0, 0);
        $chunk = 'IHDR'.$ihdr;
        $png = "\x89PNG\r\n\x1a\n".pack('N', strlen($ihdr)).$chunk.pack('N', crc32($chunk));

        try {
            app(PhotoService::class)->store(UploadedFile::fake()->createWithContent('bomb.png', $png));
            $this->fail('Memory preflight must reject before GD decoding.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('разрешение', $exception->errors()['photos'][0]);
        } finally {
            ini_set('memory_limit', $previous);
        }

        $this->assertSame([], Storage::disk(PhotoService::DISK)->allFiles());
    }

    public function test_total_pixel_cap_rejects_large_headers_before_gd_decode(): void
    {
        $ihdr = pack('NNCCCCC', 5000, 5000, 8, 2, 0, 0, 0);
        $chunk = 'IHDR'.$ihdr;
        $png = "\x89PNG\r\n\x1a\n".pack('N', strlen($ihdr)).$chunk.pack('N', crc32($chunk));

        try {
            app(PhotoService::class)->store(UploadedFile::fake()->createWithContent('too-many-pixels.png', $png));
            $this->fail('Total pixels must be bounded independently of each dimension.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('20 мегапикселей', $exception->errors()['photos'][0]);
        }

        $this->assertSame([], Storage::disk(PhotoService::DISK)->allFiles());
    }

    public function test_upload_error_is_validation_not_filesize_exception(): void
    {
        $upload = new UploadedFile('nonexistent-upload-file', 'missing.png', 'image/png', UPLOAD_ERR_NO_FILE, true);

        try {
            app(PhotoService::class)->store($upload);
            $this->fail('Invalid upload must fail before attempting file metadata access.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('photos', $exception->errors());
        }
    }

    public function test_actual_file_size_cannot_be_bypassed_by_an_underreported_upload(): void
    {
        $bytes = $this->imageBytes('source.png').str_repeat('x', PhotoService::MAX_UPLOAD_KB * 1024);
        $upload = UploadedFile::fake()->createWithContent('oversized.png', $bytes)->size(1);

        try {
            app(PhotoService::class)->store($upload);
            $this->fail('Actual file bytes must be checked, not only reported size.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('photos', $exception->errors());
        }

        $this->assertSame([], Storage::disk(PhotoService::DISK)->allFiles());
    }

    public function test_partial_storage_write_failure_compensates_the_unreferenced_uuid(): void
    {
        $disk = Storage::disk(PhotoService::DISK);
        $failing = Mockery::mock(FilesystemAdapter::class);
        $failing->shouldReceive('put')->once()->andReturnUsing(static function ($path, $bytes, $options) use ($disk): never {
            $disk->put($path, substr($bytes, 0, 12), $options);

            throw new RuntimeException('partial write');
        });
        $failing->shouldReceive('delete')->once()->andReturnUsing(static fn ($path) => $disk->delete($path));
        Storage::shouldReceive('disk')->with(PhotoService::DISK)->andReturn($failing);

        try {
            app(PhotoService::class)->store(UploadedFile::fake()->image('upload.png'));
            $this->fail('Storage failure should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('partial write', $exception->getMessage());
        }

        $this->assertSame([], $disk->allFiles());
    }

    public function test_compensation_never_deletes_a_referenced_file_but_removes_orphans(): void
    {
        $photo = Item::factory()->withPhotos()->create()->photos()->firstOrFail();
        $service = app(PhotoService::class);
        $orphan = $service->store(UploadedFile::fake()->image('orphan.png'));
        $service->cleanupUnreferenced([$photo->path, $orphan['path'], '../not-owned.webp']);
        Storage::disk(PhotoService::DISK)->assertExists($photo->path);
        Storage::disk(PhotoService::DISK)->assertMissing($orphan['path']);
    }

    public function test_unknown_database_state_retains_file_and_cleanup_never_throws(): void
    {
        $service = app(PhotoService::class);
        $orphan = $service->store(UploadedFile::fake()->image('orphan.png'));
        $service->cleanupUnreferenced([$orphan['path']], 'nonexistent_cleanup_test_connection');
        Storage::disk(PhotoService::DISK)->assertExists($orphan['path']);
    }

    public function test_storage_and_logger_failures_during_cleanup_are_both_nonthrowing(): void
    {
        $service = app(PhotoService::class);
        $orphan = $service->store(UploadedFile::fake()->image('orphan.png'));
        $disk = Storage::disk(PhotoService::DISK);
        $failing = Mockery::mock(FilesystemAdapter::class);
        $failing->shouldReceive('delete')->andThrow(new RuntimeException('storage down'));
        Storage::shouldReceive('disk')->with(PhotoService::DISK)->andReturn($failing);
        Log::shouldReceive('warning')->andThrow(new RuntimeException('logger down'));
        $service->cleanupUnreferenced([$orphan['path']]);
        $this->assertTrue($disk->exists($orphan['path']));
    }

    private function imageBytes(string $name): string
    {
        // Keep the temporary upload alive until its bytes have been read.
        $image = UploadedFile::fake()->image($name);

        return file_get_contents($image->getRealPath());
    }

    private function data(array $overrides = []): array
    {
        return array_replace([
            'type' => 'found', 'status' => 'published',
            'category_id' => Category::factory()->create()->id,
            'district_id' => District::factory()->create()->id,
            'title' => 'Найден предмет', 'description' => 'Описание найденного предмета.',
            'location_text' => 'Минск', 'event_date' => CarbonImmutable::now('Europe/Minsk')->format('Y-m-d'),
            'contact_method' => 'email',
        ], $overrides);
    }
}
