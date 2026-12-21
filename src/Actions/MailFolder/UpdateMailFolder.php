<?php

namespace FluxErp\Actions\MailFolder;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\MailFolder;
use FluxErp\Rulesets\MailFolder\UpdateMailFolderRuleset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class UpdateMailFolder extends FluxAction
{
    protected static bool $hasPermission = false;

    public static function models(): array
    {
        return [MailFolder::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateMailFolderRuleset::class;
    }

    public function performAction(): Model
    {
        $mailFolder = resolve_static(MailFolder::class, 'query')
            ->whereKey($this->data['id'])
            ->first();

        $mailFolder->fill($this->data);
        $mailFolder->save();

        return $mailFolder->withoutRelations()->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if ($this->getData('purchase_invoice_mail_folder_id')
            && resolve_static(MailFolder::class, 'query')
                ->whereKey($this->getData('purchase_invoice_mail_folder_id'))
                ->whereKeyNot($this->getData('id'))
                ->where(
                    'mail_account_id',
                    resolve_static(MailFolder::class, 'query')
                        ->whereKey($this->getData('id'))
                        ->value('mail_account_id')
                )
                ->doesntExist()
        ) {
            throw ValidationException::withMessages([
                'purchase_invoice_mail_folder_id' => [
                    __('The target must be another mail folder of the same mail account.'),
                ],
            ])
                ->errorBag('updateMailFolder');
        }
    }
}
