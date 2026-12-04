<?php

namespace FluxErp\Actions\MailMessage;

use FluxErp\Actions\Communication\UpdateCommunication;
use FluxErp\Actions\FluxAction;
use FluxErp\Contracts\MovesMailMessages;
use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\Communication;
use FluxErp\Models\MailFolder;
use FluxErp\Rulesets\MailMessage\MoveMailMessageRuleset;
use Illuminate\Validation\ValidationException;

class MoveMailMessage extends FluxAction
{
    protected ?Communication $message = null;

    protected ?string $remoteId = null;

    protected bool $moved = false;

    protected ?MailFolder $target = null;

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
        // The mail server is the source of truth: only once it moved the mail, flux follows.
        // A retried transaction must not move it a second time.
        if (! $this->moved) {
            $this->remoteId = $this->driver()->moveMessage($this->message, $this->target);
            $this->moved = true;
        }

        // Without a reported id the next sync of the target folder finds the mail by its
        // message id and stores the new id.
        return UpdateCommunication::make([
            'id' => $this->message->getKey(),
            'mail_folder_id' => $this->target->getKey(),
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
            ->first();
        $this->target = resolve_static(MailFolder::class, 'query')
            ->whereKey($this->getData('mail_folder_id'))
            ->first();

        $errors = [];

        if (! $this->message->mail_account_id
            || $this->message->mail_account_id !== $this->target->mail_account_id
        ) {
            $errors['mail_folder_id'][] = __('The target must be a mail folder of the same mail account.');
        } elseif ($this->message->mail_folder_id === $this->target->getKey()) {
            $errors['mail_folder_id'][] = __('The mail is already in this mail folder.');
        } elseif (! $this->message->mail_folder_id || blank($this->message->message_uid)) {
            $errors['id'][] = __('The mail is not synced with its mail server yet.');
        } elseif (! $this->driver() instanceof MovesMailMessages
            || in_array($this->message->mailAccount->protocol, ['pop3', 'nntp'], true)
        ) {
            $errors['id'][] = __('This mail account cannot move mails.');
        } elseif ($this->message->mailAccount->isSyncPaused()) {
            $errors['id'][] = __('The mail account is paused after failed logins.');
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag('moveMailMessage');
        }
    }

    protected function driver(): object
    {
        return app(MailDriverManager::class)->driver($this->message->mailAccount->protocol ?: 'imap');
    }
}
