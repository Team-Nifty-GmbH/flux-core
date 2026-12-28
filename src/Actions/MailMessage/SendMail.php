<?php

namespace FluxErp\Actions\MailMessage;

use FluxErp\Actions\Communication\CreateCommunication;
use FluxErp\Actions\DispatchableFluxAction;
use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Mail\GenericMail;
use FluxErp\Models\Communication;
use FluxErp\Models\EmailTemplate;
use FluxErp\Models\MailAccount;
use FluxErp\Rules\MediaSource;
use FluxErp\Rulesets\MailMessage\SendMailRuleset;
use FluxErp\Support\MediaLibrary\MediaAccess;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Signed;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Throwable;

class SendMail extends DispatchableFluxAction
{
    use DetectsConcurrencyErrors;

    protected ?int $communicationId = null;

    protected array $dontTrim = [
        'html_body',
        'text_body',
    ];

    protected bool $force = false;

    public static function models(): array
    {
        return [Communication::class];
    }

    protected function getRulesets(): string|array
    {
        return SendMailRuleset::class;
    }

    public function forCommunication(Communication $communication): static
    {
        $this->communicationId = $communication->getKey();

        return $this;
    }

    // for files the system picked itself, never for ids from a request
    public function force(bool $force = true): static
    {
        $this->force = $force;

        return $this;
    }

    public function performAction(): array
    {
        $mail = GenericMail::make($this->data, $this->getData('blade_parameters'));
        $mail->communicationId = $this->resolveCommunication()->getKey();

        $mailer = Mail::mailer();
        $useDefaultMailer = true;

        if ($mailAccountId = $this->getData('mail_account_id')) {
            $mailAccount = resolve_static(MailAccount::class, 'query')
                ->whereKey($mailAccountId)
                ->first();

            if ($mailAccount) {
                $mailer = $mailAccount->mailer();
                $mail->from(
                    $mailAccount->smtp_email ?? config('mail.from.address'),
                    $this->getData('from_name')
                        ?: $mailAccount->smtp_from_name
                        ?: auth()->user()?->name
                        ?? $mailAccount->smtp_email
                        ?? config('mail.from.address')
                );
                $useDefaultMailer = false;
            }
        }

        try {
            $message = $mailer
                ->to($this->getData('to'))
                ->cc($this->getData('cc') ?? [])
                ->bcc($this->getData('bcc') ?? []);

            if (($this->getData('queue') ?? false) && $useDefaultMailer) {
                $message->queue($mail);
            } else {
                $message->send($mail);
            }

            return [
                'success' => true,
                'message' => __('Email(s) sent successfully!'),
            ];
        } catch (Throwable $e) {
            // The database already rolled the transaction back, only running the action again helps.
            // Nothing was sent yet, these errors occur while the mail and its documents are built.
            if ($this->causedByConcurrencyError($e)) {
                throw $e;
            }

            $mail->failed($e);

            return [
                'success' => false,
                'message' => __('Failed to send email!'),
                'error' => $e->getMessage(),
            ];
        }
    }

    protected function applyTemplate(
        EmailTemplate $template,
    ): void {
        if ($languageId = $this->getData('language_id')) {
            $template->localize($languageId);
        }

        $bladeParameters = $this->getData('blade_parameters');
        $templateData = $bladeParameters instanceof SerializableClosure
            ? $bladeParameters->getClosure()()
            : $bladeParameters ?? [];

        $errors = [];
        foreach (['subject', 'html_body', 'text_body'] as $field) {
            $templateValue = html_entity_decode($template->{$field} ?? '');
            $givenValue = html_entity_decode($this->getData($field) ?? '');

            $isUnchanged = $field === 'subject'
                ? Str::squish(strip_tags($givenValue)) === Str::squish(strip_tags($templateValue))
                : $givenValue === $templateValue;

            if (! $givenValue || $isUnchanged) {
                try {
                    $this->data[$field] = $templateData
                        ? (string) render_editor_blade($templateValue, $templateData, true)
                        : $templateValue;
                } catch (Throwable) {
                    $errors[$field] = ['The template could not be rendered, check the variables it uses.'];
                }

                continue;
            }

            if (
                $templateData
                && preg_match(
                    '/\{\{|\{!!|@(php|if|unless|isset|empty|foreach|forelse|for|while|switch)\b/',
                    $givenValue
                )
            ) {
                $errors[$field] = [
                    'Template code is only evaluated in the unchanged template, use placeholders in an edited text.',
                ];

                continue;
            }

            $this->data[$field] = $givenValue;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)
                ->errorBag('sendMail');
        }

        $this->data['to'] = $this->getData('to') ?: ($template->to ?? []);
        $this->data['cc'] = array_unique(array_merge($this->getData('cc') ?? [], $template->cc ?? []));
        $this->data['bcc'] = array_unique(array_merge($this->getData('bcc') ?? [], $template->bcc ?? []));

        $templateAttachments = $template->getMedia()
            ->map(fn (Media $media) => [
                'id' => $media->getKey(),
                'name' => $media->file_name,
            ])
            ->toArray();

        $this->data['attachments'] = array_merge(
            $this->getData('attachments') ?? [],
            $templateAttachments
        );
    }

    protected function prepareForValidation(): void
    {
        $this->data['to'] = Arr::wrap($this->getData('to') ?? []);
        $this->data['cc'] = Arr::wrap($this->getData('cc') ?? []);
        $this->data['bcc'] = Arr::wrap($this->getData('bcc') ?? []);
    }

    protected function resolveCommunication(): Communication
    {
        $communication = $this->communicationId
            ? resolve_static(Communication::class, 'query')
                ->whereKey($this->communicationId)
                ->where(
                    fn (Builder $query) => $query
                        ->whereNull('message_id')
                        ->orWhereNotNull('send_error')
                )
                ->where('communication_type_enum', CommunicationTypeEnum::Mail)
                ->first()
            : null;

        return $communication ?? CreateCommunication::make([
            'communication_type_enum' => CommunicationTypeEnum::Mail,
            'mail_account_id' => $this->getData('mail_account_id'),
            'to' => $this->getData('to'),
            'cc' => $this->getData('cc'),
            'bcc' => $this->getData('bcc'),
            'subject' => $this->getData('subject'),
            'text_body' => $this->getData('text_body'),
            'html_body' => $this->getData('html_body'),
            'communicatables' => array_map(
                fn (array $communicatable): array => Arr::only(
                    $communicatable,
                    ['communicatable_type', 'communicatable_id']
                ),
                $this->getData('communicatables') ?? []
            ),
        ])
            ->validate()
            ->execute();
    }

    protected function validateData(): void
    {
        Validator::validate(
            $this->getData(),
            Arr::only(
                $this->getRules(),
                [
                    'template_id',
                    'blade_parameters',
                    'blade_parameters_serialized',
                ]
            )
        );

        $bladeParameters = $this->getData('blade_parameters');
        if ($this->getData('blade_parameters_serialized') && is_string($bladeParameters)) {
            try {
                $bladeParameters = unserialize(
                    $bladeParameters,
                    ['allowed_classes' => [SerializableClosure::class, Signed::class]]
                );
            } catch (Throwable) {
                $bladeParameters = false;
            }
        }

        if (! $bladeParameters instanceof SerializableClosure
            && ! is_array($bladeParameters)
            && ! is_null($bladeParameters)
        ) {
            throw ValidationException::withMessages([
                'blade_parameters' => ['The blade parameters must be null, an array or a serialized closure.'],
            ])
                ->errorBag('sendMail');
        }

        $this->data['blade_parameters'] = $bladeParameters;

        if ($this->getData('template_id')) {
            $template = resolve_static(EmailTemplate::class, 'query')
                ->whereKey($this->getData('template_id'))
                ->first();

            if ($template) {
                $this->applyTemplate($template);
            }
        }

        if (! blank($this->getData('subject'))) {
            $this->data['subject'] = render_mail_subject(
                $this->getData('subject'),
                $bladeParameters instanceof SerializableClosure
                    ? $bladeParameters->getClosure()()
                    : $bladeParameters ?? []
            );
        }

        $mediaIds = [];
        foreach ($this->getData('attachments') ?? [] as $key => $attachment) {
            $id = is_array($attachment) ? data_get($attachment, 'id') : $attachment;

            // the database would read "5x" and true as numbers as well
            if (is_array($attachment) && $id && ! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                throw ValidationException::withMessages([
                    'attachments.' . $key . '.id' => ['The attachment is not a valid file.'],
                ])
                    ->errorBag('sendMail');
            }

            if ($id && (is_int($id) || is_array($attachment))) {
                $mediaIds[] = (int) $id;
            }
        }

        if (
            $mediaIds
            && ! $this->force
            && ! resolve_static(MediaAccess::class, 'allowsKeys', ['keys' => $mediaIds])
        ) {
            throw UnauthorizedException::forPermissions(['action.' . static::name()]);
        }

        // a path is attached as it is, so it may only point at a staged upload
        foreach ($this->getData('attachments') ?? [] as $key => $attachment) {
            $path = is_array($attachment) ? data_get($attachment, 'path') : $attachment;

            if ((is_string($path) || (is_array($attachment) && array_key_exists('path', $attachment)))
                && ! resolve_static(MediaSource::class, 'isStagedPath', ['path' => $path])
            ) {
                throw ValidationException::withMessages([
                    'attachments.' . $key . '.path' => ['The attachment is not a valid file.'],
                ])
                    ->errorBag('sendMail');
            }
        }

        parent::validateData();
    }
}
