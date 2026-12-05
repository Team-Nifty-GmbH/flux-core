<?php

namespace FluxErp\Support\MediaLibrary\ImageGenerators;

use Illuminate\Support\Facades\Log;
use ImagickException;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ImageGenerators\Pdf as BasePdf;
use Spatie\PdfToImage\Pdf as PdfToImage;

class Pdf extends BasePdf
{
    protected int $resolution = 144;

    public function convert(string $file, ?Conversion $conversion = null): string
    {
        $imageFile = pathinfo($file, PATHINFO_DIRNAME) . '/' . pathinfo($file, PATHINFO_FILENAME) . '.jpg';

        try {
            $pdf = app(PdfToImage::class, ['filename' => $file]);

            $pdf->selectPage($conversion?->getPdfPageNumber() ?? 1)
                ->resolution($this->resolutionWithinPixelLimit($pdf))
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

    protected function resolutionWithinPixelLimit(PdfToImage $pdf): int
    {
        $maxPixels = (int) config('flux.media.max_image_pixels');
        $size = $pdf->getSize();
        $points = $size->width * $size->height;

        if ($maxPixels <= 0 || $points <= 0) {
            return $this->resolution;
        }

        return max(1, min($this->resolution, (int) floor(72 * sqrt($maxPixels / $points))));
    }
}
