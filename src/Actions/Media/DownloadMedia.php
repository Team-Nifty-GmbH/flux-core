<?php

namespace FluxErp\Actions\Media;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Media;
use FluxErp\Rulesets\Media\DownloadMediaRuleset;
use FluxErp\Support\MediaLibrary\ContentDisposition;
use FluxErp\Support\MediaLibrary\MediaAccess;
use FluxErp\Support\MediaLibrary\StreamedFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\HeaderUtils;

class DownloadMedia extends FluxAction
{
    public static function models(): array
    {
        return [Media::class];
    }

    protected function getRulesets(): string|array
    {
        return DownloadMediaRuleset::class;
    }

    public function performAction(): mixed
    {
        /** @var Media $media */
        $media = resolve_static(Media::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        $mediaPath = $media->getPath();
        $fileName = $media->file_name;

        if ($conversion = $this->getData('conversion')) {
            $mediaPath = $media->getPath($conversion);
            $fileName = $conversion . '_' . $fileName;
        }

        $response = match (strtolower($this->getData('as'))) {
            'base64' => base64_encode(stream_get_contents($media->stream($conversion ?? ''))),
            'url' => $media->getUrl($conversion ?? ''),
            'path' => $mediaPath,
            default => is_file($mediaPath)
                ? response()->download($mediaPath, $fileName)
                : StreamedFile::response(
                    Storage::disk($conversion ? $media->conversions_disk : $media->disk),
                    $media->getPathRelativeToRoot($conversion ?? ''),
                    $fileName,
                    [
                        'Content-Disposition' => ContentDisposition::make(
                            HeaderUtils::DISPOSITION_ATTACHMENT,
                            $fileName
                        ),
                    ]
                )
        };

        if (! is_string($response)) {
            static::setReturnResult(true);
        } else {
            static::setReturnResult(false);
        }

        return $response;
    }

    protected function validateData(): void
    {
        $media = resolve_static(Media::class, 'query')
            ->when(
                $this->getData('id'),
                fn (Builder $query) => $query->whereKey($this->getData('id')),
                fn (Builder $query) => $query->where('file_name', $this->getData('file_name'))
                    ->where('model_type', $this->getData('model_type'))
                    ->where('model_id', $this->getData('model_id'))
            )
            ->first();

        if (
            ! $media
            || (
                $this->getData('conversion')
                && ! $media?->hasGeneratedConversion($this->getData('conversion'))
            )
        ) {
            throw ValidationException::withMessages([
                'media' => 'File not found',
            ])
                ->status(404);
        }

        if (! auth()->check() && $media->disk !== 'public') {
            throw UnauthorizedException::forPermissions(['action.' . static::name()]);
        }

        if (
            resolve_static(MediaAccess::class, 'appliesToUser')
            && ! resolve_static(MediaAccess::class, 'allows', ['media' => $media])
        ) {
            throw UnauthorizedException::forPermissions(['action.' . static::name()]);
        }

        // A missing file otherwise surfaces as a 500 from response()->download().
        // Check through the disk, remote disks have no local path.
        if (! Storage::disk($media->disk)->exists(
            $media->getPathRelativeToRoot($this->getData('conversion') ?? '')
        )) {
            throw ValidationException::withMessages([
                'media' => 'File not found',
            ])
                ->status(404);
        }

        parent::validateData();

        $this->data['id'] ??= $media?->getKey();
    }
}
