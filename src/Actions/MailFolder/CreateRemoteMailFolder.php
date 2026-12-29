<?php

namespace FluxErp\Actions\MailFolder;

use FluxErp\Actions\FluxAction;
use FluxErp\Contracts\ManagesMailFolders;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use FluxErp\Rulesets\MailFolder\CreateRemoteMailFolderRuleset;
use FluxErp\Traits\Action\ChecksMailServerSupport;
use Illuminate\Validation\ValidationException;

class CreateRemoteMailFolder extends FluxAction
{
    use ChecksMailServerSupport;

    protected ?MailAccount $mailAccount = null;

    protected ?MailFolder $parent = null;

    protected ?array $remoteAttributes = null;

    public static function models(): array
    {
        return [MailFolder::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateRemoteMailFolderRuleset::class;
    }

    public function performAction(): MailFolder
    {
        $this->remoteAttributes ??= $this->mailDriver($this->mailAccount)
            ->createFolder($this->mailAccount, $this->getData('name'), $this->parent);

        return CreateMailFolder::make([
            ...$this->remoteAttributes,
            'mail_account_id' => $this->mailAccount->getKey(),
            'parent_id' => $this->parent?->getKey(),
            'name' => $this->getData('name'),
        ])
            ->validate()
            ->execute();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->mailAccount = resolve_static(MailAccount::class, 'query')
            ->whereKey($this->getData('mail_account_id'))
            ->first();
        $this->parent = $this->getData('parent_id')
            ? resolve_static(MailFolder::class, 'query')
                ->whereKey($this->getData('parent_id'))
                ->first()
            : null;

        $errors = [];

        if ($this->parent && $this->parent->mail_account_id !== $this->mailAccount->getKey()) {
            $errors['parent_id'][] = __('The parent must be a mail folder of the same mail account.');
        }

        if ($error = $this->mailServerSupportError($this->mailAccount, ManagesMailFolders::class)) {
            $errors['mail_account_id'][] = $error;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag('createRemoteMailFolder');
        }
    }
}
