<?php

namespace FluxErp\Http\Controllers;

use FluxErp\Helpers\ResponseHelper;
use FluxErp\Http\Requests\ShareTargetActionsRequest;
use FluxErp\Http\Requests\ShareTargetTokenRequest;
use FluxErp\Http\Requests\ShareTargetUploadRequest;
use FluxErp\Support\ShareTarget\SharedFileActions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class ShareTargetController extends Controller
{
    public const string TOKEN_ABILITY = 'share-target';

    public const string TOKEN_SESSION_KEY = 'share_target_token_id';

    /**
     * Hands the native share sheet its own token, so it never needs the session of the app.
     */
    public function token(ShareTargetTokenRequest $request): JsonResponse
    {
        $user = $request->user('web');
        $name = 'Share target: ' . $request->validated('device_id');

        $user->tokens()->where('name', $name)->delete();
        $token = $user->createToken($name, [static::TOKEN_ABILITY], now()->addDays(90));

        session([static::TOKEN_SESSION_KEY => $token->accessToken->getKey()]);

        return ResponseHelper::createResponseFromBase(
            statusCode: 201,
            data: ['token' => $token->plainTextToken]
        );
    }

    public function actions(ShareTargetActionsRequest $request): JsonResponse
    {
        $this->useWebPermissions($request->user());

        return ResponseHelper::createResponseFromBase(
            statusCode: 200,
            data: [
                'user' => $request->user()->name,
                'actions' => array_map(
                    fn (array $action): array => Arr::except($action, 'class'),
                    SharedFileActions::forMimeTypes($request->validated('mime_types'))
                ),
            ]
        );
    }

    public function store(ShareTargetUploadRequest $request): JsonResponse
    {
        $this->useWebPermissions($request->user());

        $files = $request->validated('files');
        $action = Arr::first(
            SharedFileActions::forMimeTypes(
                array_map(fn (UploadedFile $file): ?string => $file->getMimeType(), $files)
            ),
            fn (array $action): bool => $action['name'] === $request->validated('action')
        );

        if (! $action) {
            throw ValidationException::withMessages(['action' => [__('Invalid action.')]]);
        }

        if (! $action['enabled']) {
            throw ValidationException::withMessages([
                'files' => [__('This action does not support the shared files.')],
            ]);
        }

        $redirect = app($action['class'])->handleSharedFiles($files);

        return ResponseHelper::createResponseFromBase(
            statusCode: 201,
            data: ['url' => $redirect ? url($redirect) : null]
        );
    }

    /**
     * The token stands for a web session, so the share sheet offers what the share target
     * page offers. Roles without a sanctum mirror have no permissions on the sanctum guard.
     */
    private function useWebPermissions(Authenticatable $user): void
    {
        Auth::shouldUse('web');
        Auth::setUser($user);
    }
}
