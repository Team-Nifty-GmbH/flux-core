<?php

namespace FluxErp\View\Printing\Communication;

use Dom\HTMLDocument;
use FluxErp\Models\Communication;
use FluxErp\Models\Media;
use FluxErp\View\Printing\PrintableView;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;

class CommunicationView extends PrintableView
{
    public Communication $model;

    public function __construct(Communication $communication)
    {
        $this->model = $communication;
    }

    public function render(): View|Factory
    {
        $model = clone $this->model;
        $model->html_body = $this->embedImages($model->html_body);

        return view('print::communication.communication', [
            'model' => $model,
        ]);
    }

    public function getFileName(): string
    {
        return $this->getSubject();
    }

    public function getModel(): Communication
    {
        return $this->model;
    }

    public function getSubject(): string
    {
        return $this->model->subject ?: __($this->model->communication_type_enum->name)
            . (
                $this->model->date
                    ? ' ' . __('from') . ' ' . $this->model->date->locale(app()->getLocale())->isoFormat('L')
                    : ''
            );
    }

    // The layout around the mail still loads its stylesheets and images from the own hosts. The mail body
    // reaches none of them: embedImages keeps only data uris and the sanitizer drops css urls.
    protected function allowedRemoteHosts(): array
    {
        return array_values(array_diff(
            parent::allowedRemoteHosts(),
            ['localhost', '127.0.0.1']
        ));
    }

    protected function embedImages(?string $html): ?string
    {
        if (blank($html)) {
            return $html;
        }

        $attachments = $this->model->getMedia('attachments')
            ->keyBy(fn (Media $media): string => Str::before($media->getUrl(), '?'));
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        foreach ($document->querySelectorAll('img') as $image) {
            $source = trim($image->getAttribute('src') ?? '');
            $image->removeAttribute('srcset');

            if (Str::startsWith(Str::lower($source), 'data:')) {
                if (! $this->isRasterImage($source)) {
                    $image->remove();
                }

                continue;
            }

            $embedded = $this->embedMedia(
                $attachments->get(Str::before(url($source), '?'))
            );

            if (is_null($embedded)) {
                $image->remove();
            } else {
                $image->setAttribute('src', $embedded);
            }
        }

        return $document->body?->innerHTML ?? '';
    }

    // The mail body is content from outside and not a print template
    protected function isPhpEnabled(): bool
    {
        return false;
    }

    protected function isRasterImage(string $dataUri): bool
    {
        $content = base64_decode(Str::after($dataUri, ';base64,'), true);

        return $content !== false
            && in_array(
                data_get(getimagesizefromstring($content) ?: [], 2),
                [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP],
                true
            );
    }
}
