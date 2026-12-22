<?php

namespace Database\Factories\Support;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Small, genuine GD WebP fixtures; no uploaded originals or personal information. */
final class WebpFixture
{
    public static function write(string $disk, string $path, int $variant = 0, int $width = 320, int $height = 240): array
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagewebp')) {
            throw new RuntimeException('Для демонстрационных фотографий требуется расширение GD с поддержкой WebP.');
        }
        if (! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.webp\z/i', $path)) {
            throw new RuntimeException('Имя демонстрационной фотографии должно быть UUID с расширением WebP.');
        }
        if ($width < 1 || $height < 1 || $width > 1600 || $height > 1600) {
            throw new RuntimeException('Недопустимый размер демонстрационной фотографии.');
        }

        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            throw new RuntimeException('Не удалось создать демонстрационную фотографию.');
        }
        $bufferLevel = ob_get_level();
        try {
            $background = imagecolorallocate($image, 232, 240, 246);
            $object = imagecolorallocate($image, 38 + ($variant * 23 % 100), 57 + ($variant * 17 % 100), 81 + ($variant * 13 % 100));
            $accent = imagecolorallocate($image, 237, 183, 72);
            imagefill($image, 0, 0, $background);
            imagefilledrectangle($image, (int) ($width * .2), (int) ($height * .25), (int) ($width * .8), (int) ($height * .75), $object);
            imagefilledellipse($image, (int) ($width * .64), (int) ($height * .5), max(1, (int) ($width * .15)), max(1, (int) ($height * .2)), $accent);
            imagestring($image, 3, 12, 12, 'MinskFound demo '.($variant + 1), $object);

            ob_start();
            if (! imagewebp($image, null, 85)) {
                throw new RuntimeException('Не удалось преобразовать демонстрационную фотографию в WebP.');
            }
            $bytes = ob_get_clean();
            if (! is_string($bytes) || $bytes === '' || ! Storage::disk($disk)->put($path, $bytes, ['visibility' => 'private'])) {
                throw new RuntimeException('Не удалось сохранить демонстрационную фотографию.');
            }

            return [
                'disk' => $disk,
                'path' => $path,
                'mime_type' => 'image/webp',
                'size_bytes' => strlen($bytes),
                'width' => $width,
                'height' => $height,
            ];
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            imagedestroy($image);
        }
    }
}
