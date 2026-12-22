<?php

namespace App\Services;

use App\Models\ItemPhoto;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PhotoService
{
    public const DISK = 'item_photos';

    public const MAX_UPLOAD_KB = 5120;

    public const MAX_DIMENSION = 6000;

    // An extra total-pixel cap bounds GD/native memory even for progressive JPEG.
    public const MAX_PIXELS = 20_000_000;

    public const THUMBNAIL_DIMENSION = 1600;

    public const MAX_PHOTOS = 5;

    public const EXTENSIONS = ['jpeg', 'jpg', 'png', 'webp'];

    /**
     * Decode and re-encode an upload before any database transaction starts.
     * Neither the client filename nor an original image is ever persisted.
     *
     * @return array{disk: string, path: string, mime_type: string, size_bytes: int, width: int, height: int}
     */
    public function store(UploadedFile $upload): array
    {
        [$bytes, $width, $height] = $this->encode($upload);
        $path = Str::uuid()->toString().'.webp';

        try {
            $written = Storage::disk(self::DISK)->put($path, $bytes, ['visibility' => 'private']);

            if (! $written) {
                throw new RuntimeException('Не удалось сохранить фотографию.');
            }
        } catch (Throwable $exception) {
            // A throwing adapter may have written a partial file. UUID paths are
            // server-generated; still never unlink anything with a database reference.
            $this->cleanupUnreferenced([$path]);

            throw $exception;
        }

        return [
            'disk' => self::DISK,
            'path' => $path,
            'mime_type' => 'image/webp',
            'size_bytes' => strlen($bytes),
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * Best-effort compensation, also suitable for after-commit/rollback callbacks.
     * A failed transaction call does NOT prove rollback: an after-commit callback
     * can throw after the database committed. Only a successful PRIMARY read
     * confirming the absence of a reference permits deletion. On DB/storage
     * uncertainty retain the file for the retention/cleanup command.
     *
     * @param list<string> $paths
     */
    public function cleanupUnreferenced(array $paths, ?string $connectionName = null): void
    {
        foreach (array_unique(array_filter($paths, 'is_string')) as $path) {
            if (! $this->isSafePath($path)) {
                continue;
            }

            try {
                $referenced = ItemPhoto::on($connectionName)
                    ->useWritePdo()
                    ->where('disk', self::DISK)
                    ->where('path', $path)
                    ->exists();

                if (! $referenced && ! Storage::disk(self::DISK)->delete($path)) {
                    $this->warnCleanupFailure();
                }
            } catch (Throwable) {
                // No exception (including a logger exception) may escape cleanup.
                $this->warnCleanupFailure();
            }
        }
    }

    /** The caller must authorize the current parent Item, on every request. */
    public function response(ItemPhoto $photo): StreamedResponse
    {
        if ($photo->disk !== self::DISK || ! $this->isSafePath((string) $photo->path)) {
            abort(404);
        }

        try {
            $stream = Storage::disk(self::DISK)->readStream($photo->path);
        } catch (Throwable) {
            abort(404);
        }

        if (! is_resource($stream)) {
            abort(404);
        }

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'image/webp',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array{string, int, int} */
    private function encode(UploadedFile $upload): array
    {
        if (! $upload->isValid()) {
            $this->invalid('Фотография не была корректно загружена. Попробуйте ещё раз.');
        }

        $path = $upload->getRealPath();
        $extension = strtolower($upload->getClientOriginalExtension());

        if (! $path || ! is_file($path)) {
            $this->invalid('Фотография не была корректно загружена. Попробуйте ещё раз.');
        }

        $reportedSize = $upload->getSize();
        $actualSize = @filesize($path);

        if (! is_int($reportedSize) || ! is_int($actualSize) || $actualSize < 1
            || max($reportedSize, $actualSize) > self::MAX_UPLOAD_KB * 1024
            || ! in_array($extension, self::EXTENSIONS, true)) {
            $this->invalid('Допустимы фотографии JPEG, PNG и WebP размером не более 5 МБ.');
        }

        $size = max($reportedSize, $actualSize);
        $dimensions = @getimagesize($path);
        $mime = $dimensions['mime'] ?? null;
        $allowedExtensions = [
            'image/jpeg' => ['jpeg', 'jpg'],
            'image/png' => ['png'],
            'image/webp' => ['webp'],
        ];

        if (! $dimensions || ! isset($allowedExtensions[$mime])
            || ! in_array($extension, $allowedExtensions[$mime], true)
            || $upload->getMimeType() !== $mime) {
            $this->invalid('Файл должен содержать корректное изображение JPEG, PNG или WebP.');
        }

        $width = (int) $dimensions[0];
        $height = (int) $dimensions[1];

        if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            $this->invalid('Размер фотографии не должен превышать 6000 × 6000 пикселей.');
        }

        if ($width * $height > self::MAX_PIXELS) {
            $this->invalid('Фотография не должна превышать 20 мегапикселей. Уменьшите её разрешение.');
        }

        // Check headers BEFORE GD decoding to avoid decompression bombs/OOM.
        // Some deployments have a lower PHP memory_limit than a 20MP decode needs.
        $this->assertMemoryBudget($width, $height, $size);

        if (! extension_loaded('gd') || ! function_exists('imagewebp')) {
            throw new RuntimeException('Обработка фотографий временно недоступна.');
        }

        $source = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
        };

        if (! $source instanceof GdImage) {
            $this->invalid('Не удалось прочитать изображение. Выберите другую фотографию.');
        }

        $target = null;

        try {
            // Verify decoded dimensions as well, rather than trusting only a header.
            if (imagesx($source) !== $width || imagesy($source) !== $height) {
                $this->invalid('Файл содержит некорректное изображение.');
            }

            $ratio = min(1, self::THUMBNAIL_DIMENSION / max($width, $height));
            $outputWidth = max(1, (int) floor($width * $ratio));
            $outputHeight = max(1, (int) floor($height * $ratio));
            $target = imagecreatetruecolor($outputWidth, $outputHeight);

            if (! $target instanceof GdImage) {
                throw new RuntimeException('Не удалось обработать фотографию.');
            }

            imagealphablending($target, false);
            imagesavealpha($target, true);
            $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
            imagefill($target, 0, 0, $transparent);

            if (! imagecopyresampled($target, $source, 0, 0, 0, 0, $outputWidth, $outputHeight, $width, $height)) {
                throw new RuntimeException('Не удалось обработать фотографию.');
            }

            // A new pixel-only GD canvas strips EXIF/GPS, ancillary chunks and
            // appended payloads even when no resize was necessary.
            ob_start();

            try {
                $encoded = imagewebp($target, null, 85);
                $bytes = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }

            if (! $encoded || strlen($bytes) < 12 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
                throw new RuntimeException('Не удалось обработать фотографию.');
            }

            return [$bytes, $outputWidth, $outputHeight];
        } finally {
            if ($target instanceof GdImage) {
                imagedestroy($target);
            }

            imagedestroy($source);
        }
    }

    private function assertMemoryBudget(int $width, int $height, int $size): void
    {
        $setting = trim((string) ini_get('memory_limit'));

        if ($setting === '' || $setting === '-1') {
            return;
        }

        $unit = strtolower(substr($setting, -1));
        $limit = (int) $setting * match ($unit) {
            'g' => 1024 * 1024 * 1024,
            'm' => 1024 * 1024,
            'k' => 1024,
            default => 1,
        };
        $ratio = min(1, self::THUMBNAIL_DIMENSION / max($width, $height));
        $targetPixels = max(1, (int) floor($width * $ratio)) * max(1, (int) floor($height * $ratio));
        $estimate = $width * $height * 6 + $targetPixels * 8 + $size * 2 + 8 * 1024 * 1024;

        if ($limit > 0 && memory_get_usage(true) + $estimate > $limit) {
            $this->invalid('Фотография слишком большая для обработки. Уменьшите её разрешение.');
        }
    }

    private function isSafePath(string $path): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.webp\z/iD', $path) === 1;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['photos' => $message]);
    }

    private function warnCleanupFailure(): void
    {
        try {
            Log::warning('Не удалось выполнить очистку файлов фотографий; требуется повторная очистка.');
        } catch (Throwable) {
            // Cleanup must remain non-throwing even if logging is unavailable.
        }
    }
}
