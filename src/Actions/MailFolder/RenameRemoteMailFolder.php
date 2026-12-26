<?php

namespace FluxErp\Actions\MailFolder;

use FluxErp\Actions\FluxAction;
use FluxErp\Contracts\ManagesMailFolders;
use FluxErp\Models\MailFolder;
use FluxErp\Rulesets\MailFolder\RenameRemoteMailFolderRuleset;
use FluxErp\Traits\Action\ChecksMailServerSupport;
use Illuminate\Validation\ValidationException;

class RenameRemoteMailFolder extends FluxAction
{
    use ChecksMailServerSupport;

    protected ?MailFolder $mailFolder = null;

    protected ?array $slugs = null;

    public static function models(): array
    {
        return [MailFolder::class];
    }

    protected function getRulesets(): string|array
    {
        return RenameRemoteMailFolderRuleset::class;
    }

    public function performAction(): MailFolder
    {
        $this->slugs ??= $this->mailDriver($this->mailFolder->mailAccount)
            ->renameFolder($this->mailFolder, $this->getData('name'));

        foreach ($this->slugs as $id => $slug) {
            UpdateMailFolder::make([
                'id' => $id,
                'slug' => $slug,
                ...($id === $this->mailFolder->getKey() ? ['name' => $this->getData('name')] : []),
            ])
                ->validate()
                ->execute();
        }

        return $this->mailFolder->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->mailFolder = resolve_static(MailFolder::class, 'query')
            ->whereKey($this->getData('id'))
            ->with('mailAccount')
            ->first();

        $error = $this->mailFolder->is_sent || $this->mailFolder->is_trash || $this->mailFolder->is_junk
            ? __('The sent, trash or junk folder cannot be renamed or deleted.')
            : $this->mailServerSupportError($this->mailFolder->mailAccount, ManagesMailFolders::class);

        if ($error) {
            throw ValidationException::withMessages(['id' => [$error]])->errorBag('renameRemoteMailFolder');
        }
    }
}
