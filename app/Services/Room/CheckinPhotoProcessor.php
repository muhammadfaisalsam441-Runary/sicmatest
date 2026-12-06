<?php

namespace App\Services\Room;

use GdImage;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Mengonversi dan menyimpan foto check-in ruangan ke format WebP terkompresi via GD.
 */
class CheckinPhotoProcessor
{
    private const int MAX_DIMENSION = 1280;

    private const int WEBP_QUALITY = 80;

    /**
     * Proses dan simpan foto check-in sebagai WebP (atau simpan mentah bila GD/WebP tidak tersedia).
     *
     * @return array{path: string, mime: string, size: int}
     */
    public function store(UploadedFile $photo, string $directory, string $disk = 'local'): array
    {
        $cleanDirectory = trim($directory, '/');

        if (! $this->supportsWebp()) {
            return $this->storeRaw($photo, $cleanDirectory, $disk);
        }

        $processed = $this->processToWebp($photo, $cleanDirectory, $disk);

        if ($processed !== null) {
            return $processed;
        }

        return $this->storeRaw($photo, $cleanDirectory, $disk);
    }

    private function supportsWebp(): bool
    {
        return extension_loaded('gd') && function_exists('imagewebp');
    }

    /**
     * @return array{path: string, mime: string, size: int}|null
     */
    private function processToWebp(UploadedFile $photo, string $directory, string $disk): ?array
    {
        $sourcePath = $photo->getRealPath() ?: $photo->getPathname();

        if ($sourcePath === '' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
            return null;
        }

        $sourceImage = null;
        $canvas = null;
        $tempPath = null;

        try {
            $imageInfo = @getimagesize($sourcePath);
            $mime = is_array($imageInfo) && isset($imageInfo['mime'])
                ? strtolower((string) $imageInfo['mime'])
                : strtolower((string) ($photo->getMimeType() ?: ''));

            $sourceImage = $this->decodeImage($sourcePath, $mime);

            if (! $sourceImage instanceof GdImage) {
                return null;
            }

            if ($mime === 'image/jpeg') {
                $sourceImage = $this->normalizeExifOrientation($sourceImage, $sourcePath);
            }

            $sourceImage = $this->ensureTrueColorAlpha($sourceImage);

            $width = imagesx($sourceImage);
            $height = imagesy($sourceImage);

            if ($width <= 0 || $height <= 0) {
                return null;
            }

            [$targetWidth, $targetHeight] = $this->fitDimensions($width, $height, self::MAX_DIMENSION);

            $canvas = imagecreatetruecolor($targetWidth, $targetHeight);

            if (! $canvas instanceof GdImage) {
                return null;
            }

            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);

            if ($transparent !== false) {
                imagefill($canvas, 0, 0, $transparent);
            }

            if (! imagecopyresampled($canvas, $sourceImage, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height)) {
                return null;
            }

            $tempPath = tempnam(sys_get_temp_dir(), 'sicma_webp_');

            if ($tempPath === false) {
                return null;
            }

            if (! @imagewebp($canvas, $tempPath, self::WEBP_QUALITY) || ! is_file($tempPath)) {
                return null;
            }

            clearstatcache(true, $tempPath);
            $size = filesize($tempPath);

            if ($size === false || $size <= 0) {
                return null;
            }

            $filename = Str::uuid().'.webp';
            $storedPath = Storage::disk($disk)->putFileAs($directory, new File($tempPath), $filename);

            if ($storedPath === false) {
                throw new RuntimeException('Gagal menyimpan foto check-in WebP ke penyimpanan.');
            }

            return [
                'path' => $storedPath,
                'mime' => 'image/webp',
                'size' => (int) $size,
            ];
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable) {
            return null;
        } finally {
            if ($sourceImage instanceof GdImage) {
                imagedestroy($sourceImage);
            }

            if ($canvas instanceof GdImage) {
                imagedestroy($canvas);
            }

            if (is_string($tempPath) && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private function decodeImage(string $sourcePath, string $mime): GdImage|false
    {
        return match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($sourcePath) : false,
            'image/png' => function_exists('imagecreatefrompng') ? @imagecreatefrompng($sourcePath) : false,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
            default => false,
        };
    }

    private function normalizeExifOrientation(GdImage $image, string $sourcePath): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($sourcePath);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        if ($orientation <= 1 || $orientation > 8) {
            return $image;
        }

        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        $angle = match ($orientation) {
            3 => 180,
            6, 7 => -90,
            5, 8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = @imagerotate($image, $angle, 0);

        if (! $rotated instanceof GdImage) {
            return $image;
        }

        imagedestroy($image);

        return $rotated;
    }

    private function ensureTrueColorAlpha(GdImage $image): GdImage
    {
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function fitDimensions(int $width, int $height, int $maxDimension): array
    {
        $longest = max($width, $height);

        if ($longest <= $maxDimension) {
            return [$width, $height];
        }

        $scale = $maxDimension / $longest;

        return [
            max(1, (int) round($width * $scale)),
            max(1, (int) round($height * $scale)),
        ];
    }

    /**
     * @return array{path: string, mime: string, size: int}
     */
    private function storeRaw(UploadedFile $photo, string $directory, string $disk): array
    {
        $extension = strtolower(trim((string) ($photo->extension() ?: $photo->getClientOriginalExtension())));

        if ($extension === '') {
            $extension = 'jpg';
        }

        $filename = Str::uuid().'.'.$extension;
        $path = $photo->storeAs($directory, $filename, $disk);

        if ($path === false) {
            throw new RuntimeException('Gagal menyimpan foto check-in ke penyimpanan lokal.');
        }

        $mime = Str::limit((string) ($photo->getMimeType() ?: ($photo->getClientMimeType() ?: 'image/jpeg')), 50, '');
        $size = max(0, (int) ($photo->getSize() ?: 0));

        return [
            'path' => $path,
            'mime' => $mime,
            'size' => $size,
        ];
    }
}
