<?php

namespace App\Services\Images;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProductImageOptimizer
{
    private const MAX_DIMENSION = 1600;

    public function optimize(UploadedFile $file): string
    {
        $contents = file_get_contents($file->getRealPath());
        if (! is_string($contents)) {
            throw new RuntimeException('The uploaded product image could not be read.');
        }

        if (! extension_loaded('gd')) {
            Log::warning('GD is unavailable; product image optimization was skipped.');

            return $contents;
        }

        $image = @imagecreatefromstring($contents);
        if (! $image instanceof \GdImage) {
            throw ValidationException::withMessages([
                'image' => 'The uploaded image could not be decoded.',
            ]);
        }

        $image = $this->orient($image, $file);
        $originalWidth = imagesx($image);
        $originalHeight = imagesy($image);
        $scale = min(
            1,
            self::MAX_DIMENSION / $originalWidth,
            self::MAX_DIMENSION / $originalHeight,
        );
        $width = max(1, (int) floor($originalWidth * $scale));
        $height = max(1, (int) floor($originalHeight * $scale));
        $resized = $width !== $originalWidth || $height !== $originalHeight;

        if ($resized) {
            $optimizedImage = imagecreatetruecolor($width, $height);
            if (! $optimizedImage instanceof \GdImage) {
                imagedestroy($image);

                throw new RuntimeException('The product image could not be resized.');
            }

            if ($file->getMimeType() !== 'image/jpeg') {
                imagealphablending($optimizedImage, false);
                imagesavealpha($optimizedImage, true);
                $transparent = imagecolorallocatealpha($optimizedImage, 0, 0, 0, 127);
                imagefill($optimizedImage, 0, 0, $transparent);
            }

            imagecopyresampled(
                $optimizedImage,
                $image,
                0,
                0,
                0,
                0,
                $width,
                $height,
                $originalWidth,
                $originalHeight,
            );
            imagedestroy($image);
            $image = $optimizedImage;
        }

        ob_start();
        $encoded = match ($file->getMimeType()) {
            'image/jpeg' => imagejpeg($image, null, 82),
            'image/png' => imagepng($image, null, 6),
            'image/webp' => imagewebp($image, null, 82),
            default => false,
        };
        $optimizedContents = ob_get_clean();
        imagedestroy($image);

        if (! $encoded || ! is_string($optimizedContents)) {
            throw new RuntimeException('The uploaded product image could not be optimized.');
        }

        return ! $resized && strlen($optimizedContents) >= strlen($contents)
            ? $contents
            : $optimizedContents;
    }

    private function orient(\GdImage $image, UploadedFile $file): \GdImage
    {
        if ($file->getMimeType() !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $image;
        }

        $imageInfo = [];
        getimagesize($file->getRealPath(), $imageInfo);

        if (! isset($imageInfo['APP1'])) {
            return $image;
        }

        $metadata = exif_read_data($file->getRealPath());
        $orientation = (int) ($metadata['Orientation'] ?? 1);
        $angle = match ($orientation) {
            3 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };

        if ($angle !== 0) {
            $rotatedImage = imagerotate($image, $angle, 0);
            if (! $rotatedImage instanceof \GdImage) {
                imagedestroy($image);

                throw new RuntimeException('The uploaded product image orientation could not be corrected.');
            }

            imagedestroy($image);
            $image = $rotatedImage;
        }

        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        return $image;
    }
}
