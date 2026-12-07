<?php

namespace FluxErp\Support\MediaLibrary\ImageGenerators;

use Illuminate\Support\Facades\Log;
use Imagick;
use ImagickException;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ImageGenerators\Image as BaseImage;

class Image extends BaseImage
{
    public function convert(string $path, ?Conversion $conversion = null): string
    {
        [$width, $height] = $this->readableImageSize($path);

        if (is_null($width)) {
            Log::warning('Skipped media conversion: the image driver cannot read the file', [
                'file' => basename($path),
                'driver' => config('media-library.image_driver'),
            ]);

            return '';
        }

        $maxPixels = config('flux.media.max_image_pixels');

        if ($maxPixels > 0 && $maxPixels < $width * $height) {
            Log::warning('Skipped media conversion: image exceeds the pixel limit', [
                'file' => basename($path),
                'width' => $width,
                'height' => $height,
                'max_pixels' => $maxPixels,
            ]);

            return '';
        }

        return parent::convert($path, $conversion);
    }

    protected function readableImageSize(string $path): ?array
    {
        if (config('media-library.image_driver') === 'imagick') {
            try {
                $image = new Imagick();
                $image->pingImage($path);

                return [
                    $image->getImageWidth(),
                    $image->getImageHeight(),
                ];
            } catch (ImagickException) {
                return null;
            }
        }

        $size = @getimagesize($path);
        $gdType = match (data_get($size, 2)) {
            IMAGETYPE_AVIF => IMG_AVIF,
            IMAGETYPE_BMP => IMG_BMP,
            IMAGETYPE_GIF => IMG_GIF,
            IMAGETYPE_JPEG => IMG_JPG,
            IMAGETYPE_PNG => IMG_PNG,
            IMAGETYPE_WBMP => IMG_WBMP,
            IMAGETYPE_WEBP => IMG_WEBP,
            default => 0,
        };

        return imagetypes() & $gdType ? [$size[0], $size[1]] : null;
    }
}
