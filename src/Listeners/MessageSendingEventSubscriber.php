<?php

namespace FluxErp\Listeners;

use FluxErp\Actions\Communication\CreateCommunication;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Jobs\AppendMailToSentFolderJob;
use FluxErp\Jobs\MarkMailMessageAnsweredJob;
use FluxErp\Models\Communication;
use FluxErp\Models\MailAccount;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\File;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mime\Email;
use Throwable;

class MessageSendingEventSubscriber
{
    public function handle(MessageSending $event): void
    {
        if (! $communicationForm = data_get($event, 'data.mailMessageForm')) {
            return;
        }

        $communicationForm = $communicationForm instanceof Arrayable
            ? $communicationForm->toArray()
            : $communicationForm;

        if (! is_array($communicationForm)) {
            return;
        }

        // TODO: if a id is set for the attachment an existing media is being attached, create a relation between the communication and the media
        $communicationForm['attachments'] = array_filter(
            data_get($communicationForm, 'attachments', []),
            fn ($attachment) => ! data_get($attachment, 'id')
        );

        $communicationForm['attachments'] = array_filter(
            array_map(
                function ($attachment) {
                    $attachment['model_type'] = morph_alias(Communication::class);
                    $attachment['collection_name'] = 'attachments';
                    $attachment['media'] = is_file(data_get($attachment, 'path') ?? '')
                        ? new File($attachment['path'])
                        : null;

                    return $attachment;
                },
                data_get($communicationForm, 'attachments', [])
            ),
            fn ($attachment) => ! is_null(data_get($attachment, 'media'))
        );

        $communicationForm['communication_type_enum'] = CommunicationTypeEnum::Mail;
        $communicationForm['subject'] = (string) data_get($communicationForm, 'subject');
        $communicationForm['text_body'] = (string) data_get($communicationForm, 'body');
        $communicationForm['html_body'] = (string) data_get($communicationForm, 'html_body');
        $communicationForm['message_id'] = $this->ensureMessageId($event->message);
        $communicationForm['mail_account_id'] = $this->sendingMailAccount(
            $event->message,
            data_get($communicationForm, 'mail_account_id')
        )
            ?->getKey();

        $communication = ($communicationId = data_get($event->data, 'communicationId'))
            ? resolve_static(Communication::class, 'query')
                ->whereKey($communicationId)
                ->first()
            : null;

        if ($communication) {
            $this->stampCommunication($communication, $communicationForm);
        } else {
            unset($communicationForm['id']);

            $communication = CreateCommunication::make($communicationForm)
                ->validate()
                ->execute();
        }

        foreach (data_get($communicationForm, 'communicatables', []) as $communicatable) {
            $communicatableModel = morphed_model(data_get($communicatable, 'communicatable_type'))::query()
                ->whereKey(data_get($communicatable, 'communicatable_id'))
                ->first();

            // if the given morph has a contact id always attach to the contact
            if ($communicatableModel?->contact_id) {
                $communication->contacts()->syncWithoutDetaching($communicatableModel->contact_id);
            }
        }

        // add a tracking pixel
        $this->injectTracker($event->message, $communication);
    }

    public function handleSent(MessageSent $event): void
    {
        if (! $communicationForm = data_get($event->data, 'mailMessageForm')) {
            return;
        }

        if ($communicationId = data_get($event->data, 'communicationId')) {
            resolve_static(Communication::class, 'query')
                ->whereKey($communicationId)
                ->whereNotNull('send_error')
                ->update(['send_error' => null]);
        }

        try {
            $mailAccount = $this->sendingMailAccount($event->message, data_get($communicationForm, 'mail_account_id'));

            if ($mailAccount?->usesImap()) {
                dispatch(app(
                    AppendMailToSentFolderJob::class,
                    ['mailAccount' => $mailAccount, 'message' => $event->sent->toString()]
                ));
            }

            $answered = ($answeredId = data_get($communicationForm, 'reply_to_communication_id'))
                ? resolve_static(Communication::class, 'query')
                    ->whereKey($answeredId)
                    ->first()
                : null;

            if ($answered) {
                dispatch(app(MarkMailMessageAnsweredJob::class, ['communication' => $answered]));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function subscribe(): array
    {
        return [
            MessageSending::class => 'handle',
            MessageSent::class => 'handleSent',
        ];
    }

    protected function ensureMessageId(Email $email): string
    {
        if ($header = $email->getHeaders()->get('Message-ID')) {
            return $header->getId();
        }

        $messageId = $email->generateMessageId();
        $email->getHeaders()->addIdHeader('Message-ID', $messageId);

        return $messageId;
    }

    protected function sendingMailAccount(Email $email, int|string|null $mailAccountId = null): ?MailAccount
    {
        if ($mailAccountId) {
            return resolve_static(MailAccount::class, 'query')
                ->whereKey($mailAccountId)
                ->first();
        }

        if (! $address = data_get($email->getFrom(), '0')?->getAddress()) {
            return null;
        }

        return resolve_static(MailAccount::class, 'query')
            ->where(fn ($query) => $query->where('smtp_email', $address)->orWhere('email', $address))
            ->orderBy('id')
            ->first();
    }

    protected function stampCommunication(Communication $communication, array $communicationForm): void
    {
        $isFirstAttempt = is_null($communication->message_id);

        $communication->forceFill(Arr::only(
            $communicationForm,
            ['subject', 'html_body', 'message_id', 'mail_account_id']
        ))
            ->save();

        if (! $isFirstAttempt) {
            return;
        }

        foreach (data_get($communicationForm, 'attachments') ?? [] as $attachment) {
            try {
                UploadMedia::make(array_merge(
                    Arr::except($attachment, 'media_type'),
                    ['model_id' => $communication->getKey()]
                ))
                    ->validate()
                    ->execute();
            } catch (ValidationException) {
            }
        }
    }

    protected function injectTracker(Email $email, Communication $communication): void
    {
        $html = $email->getHtmlBody();
        $text = $email->getTextBody();

        if ($html) {
            $email->html($this->injectTrackingPixel($html, $communication));
        }

        $email->text($text . "\n\n" . '[' . $communication->uuid . ']');
    }

    protected function injectTrackingPixel($html, Communication $communication): array|string
    {
        $tracking_pixel =
            '<img border=0 width=1 alt="" height=1 src="' . route('mail-pixel', [$communication->uuid]) . '" />';

        $linebreak = app(Str::class)->random(32);
        $html = str_replace("\n", $linebreak, $html);

        if (preg_match('/^(.*<body[^>]*>)(.*)$/', $html, $matches)) {
            $html = $matches[1] . $matches[2] . $tracking_pixel;
        } else {
            $html = $html . $tracking_pixel;
        }

        return str_replace($linebreak, "\n", $html);
    }
}
