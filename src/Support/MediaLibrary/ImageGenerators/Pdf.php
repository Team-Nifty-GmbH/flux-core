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
    protected int $maxRenderSize = 2000;

    protected int $maxResolution = 144;

    protected int $probeResolution = 8;

    public function convert(string $file, ?Conversion $conversion = null): string
    {
        $imageFile = pathinfo($file, PATHINFO_DIRNAME) . '/' . pathinfo($file, PATHINFO_FILENAME) . '.jpg';
        $pageNumber = $conversion?->getPdfPageNumber() ?? 1;

        try {
            app(PdfToImage::class, ['filename' => $file])
                ->selectPage($pageNumber)
                ->resolution($this->resolution($file, $pageNumber))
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

    protected function resolution(string $file, int $pageNumber): int
    {
        $probe = app(Imagick::class);
        $probe->setResolution($this->probeResolution, $this->probeResolution);
        $probe->readImage(sprintf('%s[%d]', $file, $pageNumber - 1));

        $longestSide = max($probe->getImageWidth(), $probe->getImageHeight(), 1);
        $probe->clear();

        return max(1, min($this->maxResolution, intdiv($this->maxRenderSize * $this->probeResolution, $longestSide)));
    }
}
