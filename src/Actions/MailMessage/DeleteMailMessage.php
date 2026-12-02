<?php

namespace FluxErp\Actions\MailMessage;

use FluxErp\Actions\Communication\DeleteCommunication;
use FluxErp\Actions\FluxAction;
use FluxErp\Contracts\DeletesMailMessages;
use FluxErp\Models\Communication;
use FluxErp\Rulesets\MailMessage\DeleteMailMessageRuleset;
use FluxErp\Traits\Action\ChecksMailServerSupport;
use Illuminate\Validation\ValidationException;

class DeleteMailMessage extends FluxAction
{
    use ChecksMailServerSupport;

    protected bool $deleted = false;

    protected ?Communication $message = null;

    public static function models(): array
    {
        return [Communication::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteMailMessageRuleset::class;
    }

    public function performAction(): ?bool
    {
        if (! $this->deleted) {
            $this->mailDriver($this->message->mailAccount)->deleteMessage($this->message);
            $this->deleted = true;
        }

        return DeleteCommunication::make(['id' => $this->message->getKey()])
            ->validate()
            ->execute();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->message = resolve_static(Communication::class, 'query')
            ->whereKey($this->getData('id'))
            ->with(['mailAccount', 'mailFolder'])
            ->first();

        $error = match (true) {
            ! $this->message->mailAccount || ! $this->message->mailFolder || blank($this->message->message_uid) => __(
                'The mail is not synced with its mail server yet.'
            ),
            ! $this->message->mailFolder->is_trash && ! $this->message->mailFolder->is_junk => __(
                'Only mails in the trash or junk folder can be deleted permanently.'
            ),
            default => $this->mailServerSupportError($this->message->mailAccount, DeletesMailMessages::class),
        };

        if ($error) {
            throw ValidationException::withMessages(['id' => [$error]])->errorBag('deleteMailMessage');
        }
    }
}
