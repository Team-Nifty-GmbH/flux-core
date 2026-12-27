<?php

namespace FluxErp\Http\Controllers;

use FluxErp\Actions\DeviceToken\DeleteDeviceToken;
use FluxErp\Http\Requests\LoginMobileRequest;
use FluxErp\Listeners\RegisterMobilePushToken;
use FluxErp\Models\DeviceToken;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Throwable;

class MobileController extends Controller
{
    public function loginMobile(LoginMobileRequest $request): Redirector|RedirectResponse
    {
        if ($request->has('fcm_token')) {
            $sessionData = [
                'pending_fcm_token' => $request->input('fcm_token'),
                'pending_fcm_platform' => $request->input('platform'),
                'pending_fcm_device_id' => $request->input('device_id'),
                'pending_fcm_device_name' => $request->input('device_name'),
                'pending_fcm_device_model' => $request->input('device_model'),
                'pending_fcm_device_manufacturer' => $request->input('device_manufacturer'),
                'pending_fcm_device_os_version' => $request->input('device_os_version'),
            ];

            if (auth()->check()) {
                try {
                    session($sessionData);

                    app(RegisterMobilePushToken::class)
                        ->handle(new Login(guard: 'web', user: auth()->user(), remember: false));
                } catch (Throwable $e) {
                    report($e);
                }
            } else {
                session($sessionData);
            }
        }

        $redirect = $request->input('redirect');

        if ($redirect && $this->isPagePath($redirect)) {
            $redirectUrl = url($redirect);

            if (auth()->check()) {
                return redirect($redirectUrl);
            }

            session(['url.intended' => $redirectUrl]);

            return redirect(route('login'));
        }

        return redirect(route('dashboard', absolute: false));
    }

    public function health(): JsonResponse
    {
        return response()
            ->json([
                'timestamp' => now()->toIso8601String(),
            ]);
    }

    public function config(): JsonResponse
    {
        return response()
            ->json([
                'app_name' => config('app.name'),
            ]);
    }

    public function broadcastingConnection(): JsonResponse
    {
        return response()
            ->json([
                'key' => config('flux.vite.reverb_app_key'),
                'host' => config('flux.vite.reverb_host'),
                'port' => (int) config('flux.vite.reverb_port'),
                'scheme' => config('flux.vite.reverb_protocol'),
            ]);
    }

    public function deleteDeviceToken(string $deviceId): JsonResponse|Response
    {
        $deviceToken = resolve_static(DeviceToken::class, 'query')
            ->where('device_id', $deviceId)
            ->whereMorphedTo('authenticatable', auth()->user())
            ->first();

        if (! $deviceToken) {
            return response()
                ->json(
                    [
                        'device_id' => ['Device token not found'],
                    ],
                    404
                );
        }

        DeleteDeviceToken::make(['id' => $deviceToken->getKey()])
            ->validate()
            ->execute();

        return response()->noContent();
    }

    /**
     * Only a plain path of this server, and not the mobile login itself.
     */
    protected function isPagePath(string $path): bool
    {
        $page = strtok($path, '?#');

        return preg_match('/^\/[^\\\\[:cntrl:]]*$/Du', $path) === 1
            && ! str_contains($page, '//')
            && ! str_contains(rawurldecode($page), 'login-mobile');
    }
}
