<?php

namespace FluxErp\Actions\MailMessage;

use FluxErp\Actions\Communication\UpdateCommunication;
use FluxErp\Actions\DispatchableFluxAction;
use FluxErp\Contracts\MovesMailMessages;
use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\Communication;
use FluxErp\Models\MailFolder;
use FluxErp\Rulesets\MailMessage\MoveMailMessageRuleset;
use Illuminate\Validation\ValidationException;

class MoveMailMessage extends DispatchableFluxAction
{
    protected ?Communication $message = null;

    protected ?MailFolder $target = null;

    protected ?string $remoteId = null;

    protected bool $moved = false;

    public static function models(): array
    {
        return [Communication::class];
    }

    protected function getRulesets(): string|array
    {
        return MoveMailMessageRuleset::class;
    }

    public function performAction(): Communication
    {
        if (! $this->moved) {
            $this->remoteId = $this->driver()->moveMessage($this->message, $this->target);
            $this->moved = true;
        }

        return UpdateCommunication::make([
            'id' => $this->message?->getKey(),
            'mail_folder_id' => $this->target?->getKey(),
            'message_uid' => $this->remoteId,
            'communication_type_enum' => CommunicationTypeEnum::Mail,
        ])
            ->validate()
            ->execute();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->message = resolve_static(Communication::class, 'query')
            ->whereKey($this->getData('id'))
            ->with('mailAccount')
            ->first(['id', 'mail_account_id', 'mail_folder_id', 'message_uid']);
        $this->target = resolve_static(MailFolder::class, 'query')
            ->whereKey($this->getData('mail_folder_id'))
            ->first(['id', 'mail_account_id', 'slug', 'remote_id']);

        $errors = [];

        switch (true) {
            case ! $this->message->mail_account_id
                || $this->message->mail_account_id !== $this->target->mail_account_id:
                $errors['mail_folder_id'][] = 'The target must be a mail folder of the same mail account.';
                break;
            case $this->message->mail_folder_id === $this->target->getKey():
                $errors['mail_folder_id'][] = 'The mail is already in this mail folder.';
                break;
            case ! $this->message->mail_folder_id || blank($this->message->message_uid):
                $errors['id'][] = 'The mail is not synced with its mail server yet.';
                break;
            case ! $this->driver() instanceof MovesMailMessages
                || in_array($this->message->mailAccount->protocol, ['pop3', 'nntp'], true):
                $errors['id'][] = 'This mail account cannot move mails.';
                break;
            case $this->message->mailAccount->isSyncPaused():
                $errors['id'][] = 'The mail account is paused after failed logins.';
                break;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)
                ->errorBag('moveMailMessage');
        }
    }

    protected function driver(): object
    {
        return app(MailDriverManager::class)->driver($this->message->mailAccount->protocol ?: 'imap');
    }
}
