<?php

namespace FluxErp\Http\Middleware;

use Closure;
use FluxErp\Models\Media;
use FluxErp\Models\User;
use FluxErp\Support\MediaLibrary\MediaAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticatedUserMediaOrSignature
{
    public function handle(Request $request, Closure $next): mixed
    {
        // Guests (and embeds) keep the signed-URL contract.
        if ($request->hasValidSignature()) {
            return $next($request);
        }

        // Portal logins (Address) and any other authenticatable require a valid signature.
        if (is_a(Auth::user(), resolve_static(User::class, 'class'))) {
            $media = $request->route('media');

            // Both ways honour the global scopes registered on Media.
            if (! is_a($media, resolve_static(Media::class, 'class'))) {
                $media = resolve_static(Media::class, 'query')
                    ->whereKey($media)
                    ->first();
            }

            abort_unless($media, 404);
            abort_unless(resolve_static(MediaAccess::class, 'allows', ['media' => $media]), 403);

            return $next($request);
        }

        abort(403);
    }
}
