<?php

namespace FluxErp\Actions\User;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Language;
use FluxErp\Models\User;
use FluxErp\Rulesets\User\CreateUserRuleset;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateUser extends FluxAction
{
    protected array $dontTrim = [
        'password',
    ];

    public static function models(): array
    {
        return [User::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateUserRuleset::class;
    }

    public function performAction(): User
    {
        $mailAccounts = Arr::pull($this->data, 'mail_accounts');
        $defaultMailAccountId = Arr::pull($this->data, 'default_mail_account_id');
        $printers = Arr::pull($this->data, 'printers');
        $sendInvitation = Arr::pull($this->data, 'send_invitation');

        $user = app(User::class, ['attributes' => $this->data]);
        $user->save();

        if ($mailAccounts) {
            $mailAccounts = array_map(
                fn (int|string $mailAccountId) => [
                    'mail_account_id' => $mailAccountId,
                    'is_default' => $mailAccountId === $defaultMailAccountId,
                ],
                $mailAccounts
            );

            $user->mailAccounts()->attach($mailAccounts);
        }

        if ($printers) {
            $user->printers()->attach($printers);
        }

        if ($sendInvitation) {
            SendUserInvitation::make(['id' => $user->getKey()])
                ->validate()
                ->execute();
        }

        return $user->refresh();
    }

    protected function prepareForValidation(): void
    {
        $this->data['is_active'] ??= true;
        $this->data['language_id'] ??= resolve_static(Language::class, 'default')?->getKey();

        // An invited user sets the password through the invitation link.
        if ($this->getData('send_invitation')) {
            $this->data['password'] ??= Str::password(32);
            $this->data['user_code'] ??= $this->generateUserCode();
        }
    }

    protected function generateUserCode(): ?string
    {
        $initials = Str::upper(
            Str::substr($this->getData('firstname') ?? '', 0, 1) . Str::substr($this->getData('lastname') ?? '', 0, 1)
        );

        if (! $initials) {
            return null;
        }

        $userCode = $initials;
        for ($i = 2; resolve_static(User::class, 'query')->where('user_code', $userCode)->exists(); $i++) {
            $userCode = $initials . $i;
        }

        return $userCode;
    }

    protected function validateData(): void
    {
        parent::validateData();

        if ($this->getData('default_mail_account_id')) {
            $mailAccounts = $this->getData('mail_accounts') ?? [];

            if (! in_array($this->getData('default_mail_account_id'), $mailAccounts, true)) {
                throw ValidationException::withMessages([
                    'default_mail_account_id' => [
                        'The default mail account must be one of the selected mail accounts.',
                    ],
                ])
                    ->errorBag('createUser');
            }
        }
    }
}
