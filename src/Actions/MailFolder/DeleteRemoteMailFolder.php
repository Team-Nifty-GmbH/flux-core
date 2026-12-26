<?php

namespace FluxErp\Actions\MailFolder;

use FluxErp\Actions\FluxAction;
use FluxErp\Contracts\ManagesMailFolders;
use FluxErp\Models\Communication;
use FluxErp\Models\MailFolder;
use FluxErp\Rulesets\MailFolder\DeleteRemoteMailFolderRuleset;
use FluxErp\Traits\Action\ChecksMailServerSupport;
use Illuminate\Validation\ValidationException;

class DeleteRemoteMailFolder extends FluxAction
{
    use ChecksMailServerSupport;

    protected bool $deleted = false;

    protected ?MailFolder $mailFolder = null;

    public static function models(): array
    {
        return [MailFolder::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteRemoteMailFolderRuleset::class;
    }

    public function performAction(): ?bool
    {
        if (! $this->deleted) {
            $this->mailDriver($this->mailFolder->mailAccount)->deleteFolder($this->mailFolder);
            $this->deleted = true;
        }

        return DeleteMailFolder::make(['id' => $this->mailFolder->getKey()])
            ->validate()
            ->execute();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->mailFolder = resolve_static(MailFolder::class, 'query')
            ->whereKey($this->getData('id'))
            ->with('mailAccount')
            ->first();

        $error = match (true) {
            $this->mailFolder->is_sent || $this->mailFolder->is_trash || $this->mailFolder->is_junk => __(
                'The sent, trash or junk folder cannot be renamed or deleted.'
            ),
            $this->mailFolder->children()->exists()
                || resolve_static(Communication::class, 'query')
                    ->where('mail_account_id', $this->mailFolder->mail_account_id)
                    ->where('mail_folder_id', $this->mailFolder->getKey())
                    ->exists() => __('The mail folder still holds mails or subfolders.'),
            default => $this->mailServerSupportError($this->mailFolder->mailAccount, ManagesMailFolders::class),
        };

        if ($error) {
            throw ValidationException::withMessages(['id' => [$error]])->errorBag('deleteRemoteMailFolder');
        }
    }
}
