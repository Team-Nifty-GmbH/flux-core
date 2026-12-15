<?php

use FluxErp\Models\Contact;
use FluxErp\Models\Media;

beforeEach(function (): void {
    config(['media-library.queue_conversions_by_default' => false]);

    $this->contact = Contact::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();

    $this->addFile = function (string $fileName, Closure $write): Media {
        $path = sys_get_temp_dir() . '/' . uniqid() . '_' . $fileName;
        $write($path);

        return $this->contact->addMedia($path)->toMediaCollection('default');
    };

    $this->png = fn (int $width, int $height): Closure => function (string $path) use ($width, $height): void {
        imagepng(imagecreatetruecolor($width, $height), $path);
    };

    $this->pdf = function (array $pages): string {
        $kids = implode(' ', array_map(fn (int $index): string => ($index + 3) . ' 0 R', array_keys($pages)));
        $objects = array_merge(
            [
                '<< /Type /Catalog /Pages 2 0 R >>',
                '<< /Type /Pages /Kids [' . $kids . '] /Count ' . count($pages) . ' >>',
            ],
            array_map(
                fn (string $page): string => '<< /Type /Page /Parent 2 0 R ' . $page . ' >>',
                $pages
            )
        );

        $pdf = "%PDF-1.6\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . ' /Root 1 0 R >>'
            . "\nstartxref\n" . $xref . "\n%%EOF\n";

        $path = sys_get_temp_dir() . '/' . uniqid() . '.pdf';
        file_put_contents($path, $pdf);

        return $path;
    };

    $this->renderedSize = function (string $path): array {
        $rendered = app(FluxErp\Support\MediaLibrary\ImageGenerators\Pdf::class)->convert($path);

        [$width, $height] = getimagesize($rendered);
        unlink($rendered);

        return [$width, $height];
    };

    $this->tiff = function (string $path): void {
        $image = new Imagick();
        $image->newImage(20, 20, 'white');
        $image->writeImage('tiff:' . $path);
    };
});

test('thumbnails of an image with an extreme aspect ratio stay within their bounds', function (): void {
    $media = ($this->addFile)('banner.png', ($this->png)(1600, 2));

    expect($media->hasGeneratedConversion('thumb'))->toBeTrue()
        ->and($media->hasGeneratedConversion('thumb_800x800'))->toBeTrue();

    [$width, $height] = getimagesize($media->getPath('thumb'));
    expect($width)->toBeLessThanOrEqual(100)
        ->and($height)->toBeLessThanOrEqual(100);

    [$width, $height] = getimagesize($media->getPath('thumb_800x800'));
    expect($width)->toBeLessThanOrEqual(800)
        ->and($height)->toBeLessThanOrEqual(800);
});

test('thumbnails of a tall narrow image stay within their bounds', function (): void {
    $media = ($this->addFile)('strip.png', ($this->png)(2, 1600));

    expect($media->hasGeneratedConversion('thumb'))->toBeTrue();

    [$width, $height] = getimagesize($media->getPath('thumb'));
    expect($width)->toBeLessThanOrEqual(100)
        ->and($height)->toBeLessThanOrEqual(100);
});

test('an image above the pixel limit is stored without thumbnails', function (): void {
    config(['flux.media.max_image_pixels' => 100]);

    $media = ($this->addFile)('huge.png', ($this->png)(20, 20));

    expect($media->exists)->toBeTrue()
        ->and(file_exists($media->getPath()))->toBeTrue()
        ->and($media->hasGeneratedConversion('thumb'))->toBeFalse();
});

test('a tiff named png is stored without thumbnails when gd cannot read it', function (): void {
    config(['media-library.image_driver' => 'gd']);

    $media = ($this->addFile)('image001.png', $this->tiff);

    expect($media->exists)->toBeTrue()
        ->and(file_exists($media->getPath()))->toBeTrue()
        ->and($media->hasGeneratedConversion('thumb'))->toBeFalse();
});

test('a tiff named png gets thumbnails when imagick reads it', function (): void {
    config(['media-library.image_driver' => 'imagick']);

    $media = ($this->addFile)('image001.png', $this->tiff);

    expect($media->hasGeneratedConversion('thumb'))->toBeTrue();
});

test('a bmp named png gets thumbnails when gd reads it', function (): void {
    config(['media-library.image_driver' => 'gd']);

    $media = ($this->addFile)('screenshot.png', function (string $path): void {
        imagebmp(imagecreatetruecolor(20, 20), $path);
    });

    expect($media->hasGeneratedConversion('thumb'))->toBeTrue();
});

test('a file that is no image is stored without thumbnails', function (string $driver): void {
    config(['media-library.image_driver' => $driver]);

    $media = ($this->addFile)('fake.png', function (string $path): void {
        file_put_contents($path, 'not an image');
    });

    expect($media->exists)->toBeTrue()
        ->and($media->hasGeneratedConversion('thumb'))->toBeFalse();
})->with(['gd', 'imagick']);

test('an image above the pixel limit is stored without thumbnails under imagick', function (): void {
    config([
        'media-library.image_driver' => 'imagick',
        'flux.media.max_image_pixels' => 100,
    ]);

    $media = ($this->addFile)('huge.png', $this->tiff);

    expect($media->exists)->toBeTrue()
        ->and($media->hasGeneratedConversion('thumb'))->toBeFalse();
});

test('an svg is stored without thumbnails and never reaches imagick', function (): void {
    $media = ($this->addFile)('logo.svg', function (string $path): void {
        file_put_contents(
            $path,
            '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20"><rect width="20" height="20"/></svg>'
        );
    });

    expect($media->mime_type)->toBe('image/svg+xml')
        ->and($media->exists)->toBeTrue()
        ->and(file_exists($media->getPath()))->toBeTrue()
        ->and($media->hasGeneratedConversion('thumb'))->toBeFalse();
});

test('a pdf imagick cannot read is stored without thumbnails', function (): void {
    $media = ($this->addFile)('broken.pdf', function (string $path): void {
        file_put_contents($path, "%PDF-1.4\nnot really a pdf");
    });

    expect($media->exists)->toBeTrue()
        ->and(file_exists($media->getPath()))->toBeTrue()
        ->and($media->hasGeneratedConversion('thumb'))->toBeFalse();
});

test('a pdf with a large page is rendered within the pixel limit and still gets thumbnails', function (): void {
    config(['flux.media.max_image_pixels' => 100_000]);

    $media = ($this->addFile)('poster.pdf', function (string $path): void {
        $image = new Imagick();
        $image->setResolution(72, 72);
        $image->newImage(400, 400, 'white');
        $image->setImageFormat('pdf');
        $image->writeImage($path);
    });

    $rendered = app(FluxErp\Support\MediaLibrary\ImageGenerators\Pdf::class)->convert($media->getPath());
    [$width, $height] = getimagesize($rendered);

    expect($width * $height)->toBeLessThanOrEqual(100_000)
        ->and($media->hasGeneratedConversion('thumb'))->toBeTrue();
});

test('a pdf page that exceeds the pixel limit even at the lowest resolution is not rendered', function (): void {
    config(['flux.media.max_image_pixels' => 1_000]);

    $path = sys_get_temp_dir() . '/' . uniqid() . '_plot.pdf';
    $image = new Imagick();
    $image->newImage(4000, 4000, 'white');
    $image->setImageFormat('pdf');
    $image->writeImage($path);

    expect(app(FluxErp\Support\MediaLibrary\ImageGenerators\Pdf::class)->convert($path))->toBe('');
});

test('the resolution of a pdf preview follows the size of the rendered page', function (): void {
    config(['flux.media.max_image_pixels' => 100_000]);

    $path = sys_get_temp_dir() . '/' . uniqid() . '_pages.pdf';
    $pages = new Imagick();
    $pages->newImage(400, 400, 'white');
    $pages->setImageFormat('pdf');
    $pages->newImage(50, 50, 'white');
    $pages->setImageFormat('pdf');
    $pages->writeImages($path, true);

    [$width, $height] = getimagesize(
        app(FluxErp\Support\MediaLibrary\ImageGenerators\Pdf::class)->convert($path)
    );

    expect($width * $height)->toBeLessThanOrEqual(100_000);
});

test('a pdf is not rendered when the configured resolution is not positive', function (): void {
    config(['flux.media.max_image_pixels' => 0]);

    $path = sys_get_temp_dir() . '/' . uniqid() . '_page.pdf';
    $image = new Imagick();
    $image->newImage(100, 100, 'white');
    $image->setImageFormat('pdf');
    $image->writeImage($path);

    $generator = new class() extends FluxErp\Support\MediaLibrary\ImageGenerators\Pdf
    {
        protected int $resolution = -1;
    };

    Illuminate\Support\Facades\Log::spy();

    expect($generator->convert($path))->toBe('');

    Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->with('Skipped media conversion: pdf page exceeds the pixel limit', Mockery::any())
        ->once();
});

test('a large format pdf page is rendered within the pixel limit', function (string $page): void {
    config(['flux.media.max_image_pixels' => 1_000_000]);

    [$width, $height] = ($this->renderedSize)(($this->pdf)([$page]));

    expect($width * $height)->toBeLessThanOrEqual(1_000_000)
        ->and($width * $height)->toBeGreaterThan(500_000);
})->with([
    'plotter sheet 150 x 300 cm' => '/MediaBox [0 0 4252 8504]',
    'page scaled by user unit' => '/MediaBox [0 0 4252 8504] /UserUnit 2',
]);

test('a regular first page keeps its resolution when a later page is large format', function (): void {
    config(['flux.media.max_image_pixels' => 4_000_000]);

    expect(($this->renderedSize)(($this->pdf)([
        '/MediaBox [0 0 595 842]',
        '/MediaBox [0 0 4252 8504]',
    ])))->toBe([1190, 1684]);
});
