<?php

namespace FluxErp\Actions\User;

use FluxErp\Actions\FluxAction;
use FluxErp\Mail\UserInvitation;
use FluxErp\Models\User;
use FluxErp\Rulesets\User\SendUserInvitationRuleset;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

class SendUserInvitation extends FluxAction
{
    public static function models(): array
    {
        return [User::class];
    }

    protected function getRulesets(): string|array
    {
        return SendUserInvitationRuleset::class;
    }

    /**
     * A new token replaces the previous one, so only the latest link works. The link
     * leads to the password reset page, which takes the invitation broker from it.
     */
    public function performAction(): User
    {
        $user = resolve_static(User::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        $url = route('password.reset', [
            'token' => Password::broker('user-invitations')->createToken($user),
            'email' => $user->email,
            'invitation' => true,
        ]);

        $user->forceFill(['invited_at' => now()])->save();

        Mail::to($user->email)->queue(UserInvitation::make($url));

        return $user->refresh();
    }
}
