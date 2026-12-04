<?php

namespace FluxErp\Actions\MailMessage;

use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Models\BlockedFile;
use FluxErp\Models\Communication;
use FluxErp\Models\MailAccount;
use FluxErp\Models\Tag;
use FluxErp\Rules\MediaSource;
use FluxErp\Rulesets\Communication\CreateCommunicationRuleset;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileNameNotAllowed;
use SplFileInfo;

class CreateMailMessage extends FluxAction
{
    protected array $dontTrim = [
        'html_body',
        'text_body',
    ];

    public static function models(): array
    {
        return [Communication::class];
    }

    protected static function decodeMimeHeader(mixed $value): mixed
    {
        if (! is_string($value) || ! preg_match('/=\\?[^?]*\\?[BbQq]\\?[^?]*\\?=/', $value)) {
            return $value;
        }

        return mb_decode_mimeheader($value);
    }

    protected function getRulesets(): string|array
    {
        return CreateCommunicationRuleset::class;
    }

    public function performAction(): Communication
    {
        $tags = Arr::pull($this->data, 'tags');
        $attachments = Arr::pull($this->data, 'attachments', []);
        $this->data['html_body'] = static::decodeMimeHeader(data_get($this->data, 'html_body'));
        $this->data['subject'] = static::decodeMimeHeader(data_get($this->data, 'subject'));
        $this->data['from'] = Str::replace('"', '', data_get($this->data, 'from'));

        $mailMessage = app(Communication::class, ['attributes' => $this->data]);
        $mailMessage->save();

        if ($tags) {
            $mailMessage->attachTags(
                resolve_static(Tag::class, 'query')
                    ->whereKey($tags)
                    ->get(),
                morph_alias(Communication::class)
            );
        }

        // the maximum file size for mail messages should be managed on the mail server
        $maxFileSize = config('media-library.max_file_size');
        config(['media-library.max_file_size' => 1024 * 1024 * 500]);
        try {
            foreach ($attachments as $attachment) {
                $attachment['model_id'] = $mailMessage->id;
                $attachment['model_type'] = app(Communication::class)->getMorphClass();
                $attachment['collection_name'] = 'attachments';
                $attachment['media_type'] ??= data_get($attachment, 'media') instanceof SplFileInfo
                    || resolve_static(MediaSource::class, 'isStagedPath', ['path' => data_get($attachment, 'media')])
                    ? null
                    : 'string';

                if ($this->isBlocked(data_get($attachment, 'media'))) {
                    continue;
                }

                try {
                    UploadMedia::make($attachment)
                        ->validate()
                        ->execute();
                } catch (FileNameNotAllowed|ValidationException $exception) {
                    Log::warning('Skipped mail attachment: ' . $exception->getMessage(), [
                        'communication_id' => $mailMessage->getKey(),
                        'file_name' => data_get($attachment, 'file_name'),
                    ]);
                }
            }
        } finally {
            config(['media-library.max_file_size' => $maxFileSize]);
        }

        if ($mailMessage->mailAccount->has_auto_assign) {
            $connectedMailAddresses = resolve_static(MailAccount::class, 'query')
                ->pluck('email')
                ->toArray();
            $mailAddresses = array_diff(
                (array) $mailMessage->mail_addresses,
                $connectedMailAddresses
            );

            $mailMessage->autoAssign('email', $mailAddresses);
        }

        return $mailMessage->withoutRelations()->fresh();
    }

    protected function isBlocked(mixed $media): bool
    {
        if (! is_string($media)) {
            return false;
        }

        return resolve_static(
            BlockedFile::class,
            'isBlocked',
            ['hash' => is_file($media) ? md5_file($media) : md5($media)]
        );
    }

    protected function prepareForValidation(): void
    {
        unset($this->rules['communicatable_type'], $this->rules['communicatable_id']);
    }
}
