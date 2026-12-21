<?php

namespace FluxErp\Http\Controllers;

use FluxErp\Models\Media;
use FluxErp\Support\MediaLibrary\ContentDisposition;
use FluxErp\Support\MediaLibrary\StreamedFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PrivateMediaController extends Controller
{
    public function __invoke(
        Request $request,
        Media $media,
    ): BinaryFileResponse|StreamedResponse|RedirectResponse {
        $conversion = (string) $request->query('conversion', '');

        if (blank($conversion)) {
            return $this->original($media);
        }

        abort_unless($media->hasGeneratedConversion($conversion), 404);

        $disk = Storage::disk($media->conversions_disk);
        $relativePath = $media->getPathRelativeToRoot($conversion);

        abort_unless($disk->exists($relativePath), 404);

        $fileName = basename($relativePath);

        $disposition = ContentDisposition::make(
            HeaderUtils::DISPOSITION_INLINE,
            $fileName,
        );

        if ($disk->providesTemporaryUrls()) {
            return redirect()->away(
                $disk->temporaryUrl(
                    $relativePath,
                    now()->addMinutes(Media::PRIVATE_URL_TTL_MINUTES),
                    ['ResponseContentDisposition' => $disposition],
                )
            );
        }

        return StreamedFile::response(
            $disk,
            $relativePath,
            $fileName,
            ['Content-Disposition' => $disposition],
        );
    }

    protected function original(Media $media): BinaryFileResponse|StreamedResponse
    {
        $disk = Storage::disk($media->disk);
        $path = $media->getPathRelativeToRoot();

        abort_unless($disk->exists($path), 404);

        $headers = [
            'Content-Disposition' => ContentDisposition::make(
                HeaderUtils::DISPOSITION_INLINE,
                $media->file_name,
            ),
            'Content-Type' => $disk->mimeType($path) ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($headers['Content-Type'] !== 'application/pdf') {
            $headers['Content-Security-Policy'] = 'sandbox';
        }

        if ($media->getDiskDriverName() !== 'local') {
            return StreamedFile::response($disk, $path, $media->file_name, $headers);
        }

        return response()
            ->file($disk->path($path), $headers)
            ->setPrivate();
    }
}
