<?php

namespace FluxErp\Actions\MailFolder;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\MailFolder;
use FluxErp\Rulesets\MailFolder\CreateMailFolderRuleset;
use Illuminate\Validation\ValidationException;

class CreateMailFolder extends FluxAction
{
    protected static bool $hasPermission = false;

    public static function models(): array
    {
        return [MailFolder::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateMailFolderRuleset::class;
    }

    public function performAction(): MailFolder
    {
        $mailFolder = app(MailFolder::class, ['attributes' => $this->data]);
        $mailFolder->save();

        return $mailFolder->refresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if ($this->getData('purchase_invoice_mail_folder_id')
            && resolve_static(MailFolder::class, 'query')
                ->whereKey($this->getData('purchase_invoice_mail_folder_id'))
                ->where('mail_account_id', $this->getData('mail_account_id'))
                ->doesntExist()
        ) {
            throw ValidationException::withMessages([
                'purchase_invoice_mail_folder_id' => [
                    __('The target must be a mail folder of the same mail account.'),
                ],
            ])
                ->errorBag('createMailFolder');
        }
    }
}
