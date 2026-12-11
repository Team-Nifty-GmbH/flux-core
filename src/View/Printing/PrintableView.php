<?php

namespace FluxErp\View\Printing;

use Barryvdh\DomPDF\Facade\Pdf as PdfFacade;
use Barryvdh\DomPDF\PDF;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Dompdf\Options;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Contracts\OffersPrinting;
use FluxErp\Contracts\SignablePrintView;
use FluxErp\Models\Tenant;
use FluxErp\Printing\Printable;
use FluxErp\Traits\Makeable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\View\Component;
use Imagick;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

abstract class PrintableView extends Component implements Responsable
{
    use Makeable;

    private static ?string $layout = 'flux::layouts.printing';

    public PDF $pdf;

    public bool $preview = false;

    protected ?string $printViewName = null;

    protected array $sharedPrintData = [];

    private ?Imagick $imagick = null;

    abstract public function getFileName(): string;

    abstract public function getModel(): ?Model;

    abstract public function getSubject(): string;

    public static function getLabel(string $printViewName): string
    {
        return __($printViewName);
    }

    public static function getLayout(): ?string
    {
        return static::$layout;
    }

    public static function isPrintable(): bool
    {
        return true;
    }

    public static function setLayout(?string $layout): void
    {
        static::$layout = $layout;
    }

    public static function shouldForceDownload(): bool
    {
        return false;
    }

    public static function shouldForceEmail(): bool
    {
        return false;
    }

    public static function shouldForcePrint(): bool
    {
        return false;
    }

    public static function shouldForceRecreate(): bool
    {
        return false;
    }

    public function attachToModel(?Model $model = null): ?Media
    {
        $model = is_null($model) ? $this->getModel() : $model;

        if (! $model instanceof Model
            || ! $model instanceof HasMedia
        ) {
            return null;
        }

        $resource = fopen('php://memory', 'rb+');
        fwrite($resource, $this->pdf->output());
        rewind($resource);

        $data = [
            'model_type' => $model->getMorphClass(),
            'model_id' => $model->getKey(),
            'collection_name' => $this->getCollectionName(),
            'file_name' => now()->format('Y-m-d_H-i-s') . '_' . Str::finish($this->getFileName(), '.pdf'),
            'name' => now()->format('Y-m-d_H-i-s') . '_' . $this->getFileName(),
            'media' => $resource,
            'media_type' => 'stream',
        ];

        return UploadMedia::make($data)
            ->force()
            ->validate()
            ->execute();
    }

    public function preview(bool $preview = true): static
    {
        $this->preview = $preview;

        return $this;
    }

    public function print(): static
    {
        if (method_exists($this, 'beforePrinting')) {
            $this->beforePrinting();
        }

        $this->hydrateSharedData();
        File::ensureDirectoryExists(storage_path('fonts'));

        try {
            $html = $this->renderWithLayout()->render();
        } finally {
            $this->flushSharedData();
        }

        $this->pdf = PdfFacade::loadHTML($html)
            ->setOption('isFontSubsettingEnabled', true)
            ->setOption('isPhpEnabled', $this->isPhpEnabled())
            ->setOption('isRemoteEnabled', true)
            ->setOption('defaultMediaType', 'print')
            ->setPaper($this->getPaperSize(), $this->getPaperOrientation());

        $this->pdf->setOption('allowedRemoteHosts', $this->allowedRemoteHosts());

        $this->pdf->render();

        Printable::injectPageCount($this->pdf);

        if ($this->preview) {
            $canvas = $this->pdf->getCanvas();

            $fontMetrics = new FontMetrics($canvas, new Options(['isPhpEnabled' => true]));
            $text = __('Preview');
            $font = $fontMetrics->getFont('sans-serif');
            $textHeight = $fontMetrics->getFontHeight($font, 110);
            $textWidth = $fontMetrics->getTextWidth($text, $font, 110);

            $canvasWidth = $canvas->get_width();
            $canvasHeight = $canvas->get_height();
            $textX = ($canvasWidth - $textWidth) / 2;
            $textY = ($canvasHeight - $textHeight) / 2;

            $canvas->set_opacity(0.2, 'Multiply');
            $canvas->page_script(
                function (
                    int $pageNumber,
                    int $pageCount,
                    Canvas $canvas
                ) use ($textX, $textY, $canvasWidth, $canvasHeight, $text, $font): void {
                    $canvas->rotate(45, $canvasWidth / 2, $canvasHeight / 2);
                    $canvas->text($textX, $textY, $text, $font, 110);
                    $canvas->set_opacity(0.2, 'Multiply');
                }
            );
        }

        if (method_exists($this, 'afterPrinting')) {
            $this->afterPrinting();
        }

        if (! $this->preview) {
            $model = $this->getModel();
            $printViewName = $this->getPrintViewName();
            activity()
                ->performedOn($model)
                ->event('pdf_created')
                ->log(
                    __(
                        ':view PDF created',
                        [
                            'view' => $model instanceof OffersPrinting && ! is_null($printViewName)
                                ? $model->getPrintViewLabel($printViewName)
                                : $printViewName,
                        ]
                    )
                );
        }

        return $this;
    }

    public function getPrintViewName(): ?string
    {
        return $this->printViewName
            ?? data_get(array_flip($this->getModel()->resolvePrintViews()), static::class);
    }

    public function renderAndHydrate(): HtmlString
    {
        $this->hydrateSharedData();

        try {
            return new HtmlString($this->renderWithLayout()->render());
        } finally {
            $this->flushSharedData();
        }
    }

    public function savePDF(?string $fileName = null, ?string $disk = null): PDF
    {
        return $this->pdf->save(Str::finish($fileName ?? $this->getFileName(), '.pdf'), $disk);
    }

    public function setPrintViewName(?string $printViewName): static
    {
        $this->printViewName = $printViewName;

        return $this;
    }

    public function shouldStore(): bool
    {
        return true;
    }

    public function streamPDF(?string $fileName = null): Response
    {
        return $this->pdf->stream(Str::finish($fileName ?? $this->getFileName(), '.pdf'));
    }

    public function toResponse($request): Response
    {
        return $this->streamPDF();
    }

    protected function allowedRemoteHosts(): array
    {
        return config('dompdf.options.allowed_remote_hosts') ?: array_filter([
            'localhost',
            '127.0.0.1',
            'fonts.googleapis.com',
            'fonts.gstatic.com',
            Str::after(config('app.url'), '://'),
            Str::after(config('app.asset_url'), '://'),
            Str::after(config('app.frontend_url'), '://'),
            Str::after(config('flux.flux_url'), '://'),
        ]);
    }

    protected function embedsSignature(): bool
    {
        return true;
    }

    protected function embedMedia(?Media $media): ?string
    {
        if (! $media || ! file_exists($media->getPath())) {
            return null;
        }

        $path = File::mimeType($media->getPath()) === 'image/svg+xml'
            ? $media->getPath('png')
            : $media->getPath();

        if (! file_exists($path)) {
            return null;
        }

        return 'data:' . File::mimeType($path) . ';base64,' . base64_encode(file_get_contents($path));
    }

    protected function flushSharedData(): void
    {
        foreach (array_keys($this->sharedPrintData ?? []) as $key) {
            View::share($key, null);
        }

        $this->sharedPrintData = [];
    }

    protected function getCollectionName(): string
    {
        return Str::kebab(class_basename($this));
    }

    protected function getPageCss(): array
    {
        return ['margin' => ['32mm', '20mm', '28mm', '18mm']];
    }

    protected function getPaperOrientation(): string
    {
        return 'portrait';
    }

    protected function getPaperSize(): array|string
    {
        return 'A4';
    }

    protected function hydrateSharedData(): void
    {
        $model = $this->getModel();

        $tenant = $model?->tenant
            ?? resolve_static(Tenant::class, 'default')
            ?? resolve_static(Tenant::class, 'query')->first();

        if ($tenant) {
            $tenant->logo = $this->embedMedia($tenant->getFirstMedia('logo'));
            $tenant->logo_small = $this->embedMedia($tenant->getFirstMedia('logo_small'));
        }

        $signaturePath = null;
        if (
            is_a(static::class, SignablePrintView::class, true)
            && $this->embedsSignature()
        ) {
            $signaturePath = $model->media()
                ->where('collection_name', 'signature')
                ->where('name', 'signature-' . $this->getPrintViewName())
                ->first()
                ?->getPath();
        }

        $this->sharedPrintData = [
            'signaturePath' => $signaturePath,
            'tenant' => $tenant,
            'subject' => $this->getSubject(),
            'printView' => Str::kebab(class_basename($this)),
            'printLayout' => static::$layout,
        ];

        View::share($this->sharedPrintData);

        $this->imagick?->clear();
        $this->imagick?->destroy();
    }

    // Inline PHP of print templates (e.g. page numbers in custom layouts)
    protected function isPhpEnabled(): bool
    {
        return true;
    }

    protected function renderFooter(): bool
    {
        return true;
    }

    protected function renderHeader(): bool
    {
        return true;
    }

    protected function renderWithLayout(): \Illuminate\View\View
    {
        return is_null(static::$layout)
            ? $this->render()
            : view(
                static::$layout,
                [
                    'slot' => $this->render(),
                    'pageCss' => $this->getPageCss(),
                    'hasHeader' => $this->renderHeader(),
                    'hasFooter' => $this->renderFooter(),
                ]
            );
    }
}
