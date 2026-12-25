<?php

namespace FluxErp\Http\Controllers;

use FluxErp\Mechanisms\FrontendAssets\FrontendAssets;
use FluxErp\Models\Communication;
use FluxErp\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Livewire\Drawer\Utils;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AssetController extends Controller
{
    public function avatar(Request $request): Response
    {
        $color = $request->input('color', '6366f1');
        $text = $request->input('text', '');

        $svg = '<svg width="24" height="24" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
            <circle cx="12" cy="12" r="12" fill="#' . $color . '"/>
            <text x="12" y="12" text-anchor="middle" dominant-baseline="central"
                  fill="white" font-size="12" font-weight="600" font-family="system-ui, -apple-system, sans-serif">
                ' . htmlspecialchars($text) . '
            </text>
        </svg>';

        return response($svg, 200, ['Content-Type' => 'image/svg+xml']);
    }

    public function favicon(): BinaryFileResponse
    {
        return response()->file(flux_path('public/pwa/images/icons-vector.svg'));
    }

    public function mailPixel(?Communication $communication = null)
    {
        if ($communication->exists && ! auth()->check()) {
            activity('communication')
                ->performedOn($communication)
                ->withProperties([
                    'ip' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ])
                ->event('communication_opened')
                ->log($communication->subject . ' opened');
        }

        $logo = resolve_static(Tenant::class, 'default')->getFirstMedia('logo_small');

        if ($logo && file_exists($logo->getPath())) {
            $path = $logo->getPath();
            $mimeType = $logo->mime_type;
        } else {
            $path = tempnam(sys_get_temp_dir(), 'mailpixel_svg_');
            $mimeType = 'image/svg+xml';
            file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>');
        }

        $response = Utils::pretendResponseIsFile(
            $path,
            $mimeType
        );

        if (str_starts_with($path, sys_get_temp_dir())) {
            app()->terminating(function () use ($path): void {
                if (file_exists($path)) {
                    unlink($path);
                }
            });
        }

        return $response;
    }

    public function manifest(): JsonResponse
    {
        return response()->json(
            data: [
                'name' => config('app.name'),
                'short_name' => config('app.name'),
                'start_url' => '/',
                'display' => 'standalone',
                'scope' => '/',
                'icons' => [
                    [
                        'src' => route('favicon'),
                        'type' => 'image/svg+xml',
                        'sizes' => 'any',
                    ],
                    [
                        'src' => '/pwa-icons/icons-192.png',
                        'type' => 'image/png',
                        'sizes' => '192x192',
                    ],
                    [
                        'src' => '/pwa-icons/icons-512.png',
                        'type' => 'image/png',
                        'sizes' => '512x512',
                    ],
                ],
            ],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    public function pwaIcon(string $file): BinaryFileResponse
    {
        $directory = realpath(flux_path('public/pwa/images'));
        $path = $directory ? realpath($directory . DIRECTORY_SEPARATOR . $file) : false;

        abort_if(
            ! $path
            || ! str_starts_with($path, $directory . DIRECTORY_SEPARATOR)
            || ! File::isFile($path),
            404
        );

        return response()->file($path);
    }

    public function pwaServiceWorker(): Response
    {
        $manifest = resolve_static(FrontendAssets::class, 'getManifest');
        $entry = data_get($manifest, 'resources/js/sw.js');

        if (! $entry) {
            abort(404);
        }

        $buildPath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'dist';
        $path = $buildPath . DIRECTORY_SEPARATOR . data_get($entry, 'file');

        if (! file_exists($path)) {
            abort(404);
        }

        return response(file_get_contents($path))
            ->header('Content-Type', 'application/javascript')
            ->header('Cache-Control', 'max-age=3600');
    }
}
