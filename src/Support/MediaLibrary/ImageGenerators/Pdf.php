<?php

namespace FluxErp\Support\MediaLibrary\ImageGenerators;

use Illuminate\Support\Facades\Log;
use Imagick;
use ImagickException;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ImageGenerators\Pdf as BasePdf;
use Spatie\PdfToImage\Pdf as PdfToImage;

class Pdf extends BasePdf
{
    protected int $probeResolution = 2;

    protected int $resolution = 144;

    public function convert(string $file, ?Conversion $conversion = null): string
    {
        $imageFile = pathinfo($file, PATHINFO_DIRNAME) . '/' . pathinfo($file, PATHINFO_FILENAME) . '.jpg';

        $page = $conversion?->getPdfPageNumber() ?? 1;

        try {
            $resolution = $this->resolutionWithinPixelLimit($file, $page);

            if ($resolution <= 0) {
                Log::warning('Skipped media conversion: pdf page exceeds the pixel limit', [
                    'file' => basename($file),
                    'page' => $page,
                ]);

                return '';
            }

            app(PdfToImage::class, ['filename' => $file])
                ->selectPage($page)
                ->resolution($resolution)
                ->save($imageFile);
        } catch (ImagickException $e) {
            Log::warning('Skipped media conversion: pdf could not be rendered', [
                'file' => basename($file),
                'error' => $e->getMessage(),
            ]);

            return '';
        }

        return $imageFile;
    }

    protected function resolutionWithinPixelLimit(string $file, int $page): int
    {
        $maxPixels = (int) config('flux.media.max_image_pixels');

        if ($maxPixels <= 0) {
            return $this->resolution;
        }

        $imagick = app(Imagick::class);
        $imagick->setResolution($this->probeResolution, $this->probeResolution);
        $imagick->readImage($file . '[' . ($page - 1) . ']');
        $width = ($imagick->getImageWidth() + 1) * 72 / $this->probeResolution;
        $height = ($imagick->getImageHeight() + 1) * 72 / $this->probeResolution;
        $imagick->clear();

        $resolution = $this->resolution;

        while (
            $resolution > 0
            && ceil($width * $resolution / 72) * ceil($height * $resolution / 72) > $maxPixels
        ) {
            $resolution--;
        }

        return $resolution;
    }
}
