<?php

namespace FluxErp\Listeners\Auth;

use FluxErp\Http\Controllers\ShareTargetController;
use FluxErp\Models\User;
use Illuminate\Auth\Events\Logout;

class RevokeShareTargetToken
{
    public function handle(Logout $event): void
    {
        if (
            ! $event->user instanceof User
            || ! $tokenId = session()->pull(ShareTargetController::TOKEN_SESSION_KEY)
        ) {
            return;
        }

        $event->user->tokens()->whereKey($tokenId)->delete();
    }
}
