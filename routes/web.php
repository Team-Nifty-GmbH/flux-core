<?php

use FluxErp\Actions\Token\CreateUserAccessToken;
use FluxErp\Http\Controllers\AssetController;
use FluxErp\Http\Controllers\FilePondChunkController;
use FluxErp\Http\Controllers\LoginLinkController;
use FluxErp\Http\Controllers\MobileController;
use FluxErp\Http\Controllers\PasskeyBridgeController;
use FluxErp\Http\Controllers\ShareTargetController;
use FluxErp\Livewire\Features\SignaturePublicLink;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::middleware('web')
    ->group(function (): void {
        if (Route::hasMacro('passkeys')) {
            Route::passkeys();

            Route::prefix('auth/passkey-bridge')
                ->name('passkey-bridge.')
                ->group(function (): void {
                    Route::get('/login', [PasskeyBridgeController::class, 'showLogin'])
                        ->name('login.show');
                    Route::post('/login/finish', [PasskeyBridgeController::class, 'finishLogin'])
                        ->name('login.finish');
                    Route::get('/register', [PasskeyBridgeController::class, 'showRegister'])
                        ->name('register.show');
                    Route::post('/register/finish', [PasskeyBridgeController::class, 'finishRegister'])
                        ->name('register.finish');
                    Route::post('/start-registration', [PasskeyBridgeController::class, 'startRegistration'])
                        ->middleware('auth:web')
                        ->name('start-registration');
                    Route::post('/exchange', [PasskeyBridgeController::class, 'exchange'])
                        ->name('exchange');
                });
        }

        Route::get('/login-mobile', [MobileController::class, 'loginMobile'])->name('mobile.login');

        Route::middleware('signed')->group(function (): void {
            Route::get('/login-link', LoginLinkController::class)->name('login-link');
            Route::get('/signature-public/{uuid}', SignaturePublicLink::class)->name('signature.public');
        });

        Route::middleware(['auth:web', '2fa.setup', 'throttle:300,1,file-pond'])->group(function (): void {
            Route::match(['POST', 'PATCH'], '/file-pond/chunk', [FilePondChunkController::class, 'handle'])
                ->name('file-pond.chunk');

            Route::post('/user/access-token', CreateUserAccessToken::class)
                ->name('user.access-token');
        });

        Route::middleware(['auth:web', '2fa.setup', 'throttle:30,1,share-target'])
            ->post('/mobile/share-target/token', [ShareTargetController::class, 'token'])
            ->name('mobile.share-target.token');

        Route::middleware('cache.headers:public;max_age=31536000;etag')->group(function (): void {
            Route::get('/avatar.svg', [AssetController::class, 'avatar'])
                ->name('avatar');
            Route::get('/manifest.json', [AssetController::class, 'manifest'])->name('manifest');
            Route::get('/pwa-service-worker', [AssetController::class, 'pwaServiceWorker'])
                ->name('pwa-service-worker');
            Route::get('/mail-pixel/{communication:uuid}', [AssetController::class, 'mailPixel'])
                ->name('mail-pixel');
            Route::get('/pwa-icons/{file}', [AssetController::class, 'pwaIcon'])
                ->where('file', '.+')
                ->name('pwa-icon');
        });
    });
