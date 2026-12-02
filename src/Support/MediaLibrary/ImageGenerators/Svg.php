<?php

namespace FluxErp\Support\MediaLibrary\ImageGenerators;

use Illuminate\Support\Facades\Log;
use Imagick;
use ImagickException;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ImageGenerators\Svg as BaseSvg;

class Svg extends BaseSvg
{
    public function convert(string $file, ?Conversion $conversion = null): string
    {
        try {
            return parent::convert($file, $conversion);
        } catch (ImagickException $e) {
            Log::warning('Skipped media conversion: svg could not be rendered', [
                'file' => basename($file),
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }

    public function requirementsAreInstalled(): bool
    {
        return parent::requirementsAreInstalled() && Imagick::queryFormats('SVG');
    }
}
