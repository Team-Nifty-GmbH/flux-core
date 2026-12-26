<?php

namespace FluxErp\Actions\MailMessage;

use FluxErp\Actions\Communication\UpdateCommunication;
use FluxErp\Actions\FluxAction;
use FluxErp\Contracts\FlagsMailMessages;
use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Models\Communication;
use FluxErp\Rulesets\MailMessage\UpdateMailMessageFlagsRuleset;
use FluxErp\Traits\Action\ChecksMailServerSupport;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class UpdateMailMessageFlags extends FluxAction
{
    use ChecksMailServerSupport;

    protected ?Communication $message = null;

    public static function models(): array
    {
        return [Communication::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateMailMessageFlagsRuleset::class;
    }

    public function performAction(): Communication
    {
        $flags = Arr::only($this->data, ['is_seen', 'is_flagged']);

        $this->mailDriver($this->message->mailAccount)->setMessageFlags($this->message, $flags);

        return UpdateCommunication::make([
            'id' => $this->message->getKey(),
            'communication_type_enum' => CommunicationTypeEnum::Mail,
            ...$flags,
        ])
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

        $error = ! $this->message->mailAccount
            || ! $this->message->mailFolder
            || blank($this->message->message_uid)
            ? __('The mail is not synced with its mail server yet.')
            : $this->mailServerSupportError($this->message->mailAccount, FlagsMailMessages::class);

        if ($error) {
            throw ValidationException::withMessages(['id' => [$error]])->errorBag('updateMailMessageFlags');
        }
    }
}
