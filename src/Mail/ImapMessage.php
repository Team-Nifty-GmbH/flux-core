<?php

namespace FluxErp\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;
use Webklex\PHPIMAP\Address;
use Webklex\PHPIMAP\Attachment;
use Webklex\PHPIMAP\Message;

readonly class ImapMessage
{
    protected const float KNOWN_TEXT_SHARE = 0.9;

    protected const int MAX_COMPARED_BYTES = 1024 * 1024;

    protected const int MAX_FILE_NAME_BYTES = 255;

    public function __construct(
        public string $messageId,
        public int $uid,
        public string $subject,
        public string $from,
        public array $to,
        public array $cc,
        public array $bcc,
        public ?string $textBody,
        public ?string $htmlBody,
        public CarbonImmutable $date,
        public bool $isSeen,
        public array $flags,
        public array $attachments,
        public ?string $authenticationResults = null,
    ) {}

    public static function fromImapMessage(Message $message, bool $withBody = true): ImapMessage
    {
        $attachments = [];
        $knownWords = null;
        $textBody = null;
        $htmlBody = null;

        if ($withBody) {
            $message->parseBody();
            $textBody = static::toUtf8($message->getTextBody());
            $htmlBody = static::toUtf8($message->getHtmlBody());

            foreach ($message->getAttachments() as $attachment) {
                /** @var Attachment $attachment */
                $unpacked = resolve_static(
                    SignedAttachmentUnpacker::class,
                    'unpack',
                    ['attachment' => $attachment]
                );

                if (! $unpacked) {
                    $attachments[] = static::storeAttachment($attachment);

                    continue;
                }

                $signedText = static::toUtf8($unpacked['text']);
                $signedHtml = static::toUtf8($unpacked['html']);

                if (blank($textBody) && blank($htmlBody)) {
                    $textBody = $signedText;
                    $htmlBody = $signedHtml;
                } else {
                    $knownWords ??= static::words($textBody . ' ' . $htmlBody);

                    if (! static::isKnownText($knownWords, blank($signedHtml) ? $signedText : $signedHtml)) {
                        $attachments[] = static::storeAttachment($attachment);
                    }
                }

                foreach ($unpacked['attachments'] as $signedAttachment) {
                    $attachments[] = static::storeAttachment($signedAttachment);
                }
            }
        }

        return new ImapMessage(
            messageId: $message->getMessageId()->toString(),
            uid: $message->getUid(),
            subject: static::toUtf8($message->getSubject()->toString()),
            from: static::toUtf8(data_get($message->getFrom(), '0.full') ?? ''),
            to: static::toUtf8($message->getTo()->toArray()),
            cc: static::toUtf8($message->getCc()->toArray()),
            bcc: static::toUtf8($message->getBcc()->toArray()),
            textBody: $textBody,
            htmlBody: $htmlBody,
            date: CarbonImmutable::parse($message->getDate()->toDate()),
            isSeen: $message->hasFlag('seen'),
            flags: $message->getFlags()->toArray(),
            attachments: array_values(array_filter($attachments)),
            authenticationResults: static::toUtf8(static::authenticationResults($message->getHeader()?->raw)),
        );
    }

    // The receiving server puts its own result on top, everything below may come from the sender.
    protected static function authenticationResults(?string $header): ?string
    {
        if (! preg_match('/^Authentication-Results:((?:.*)(?:\R[ \t].*)*)/mi', $header ?? '', $matches)) {
            return null;
        }

        return Str::squish($matches[1]) ?: null;
    }

    protected static function cleanFileName(string $name): string
    {
        $name = trim(preg_replace('/[\p{C}\/\\\\]+/u', '', static::toUtf8($name)) ?? '');

        if (strlen($name) <= static::MAX_FILE_NAME_BYTES) {
            return $name;
        }

        $extension = mb_strcut(pathinfo($name, PATHINFO_EXTENSION), 0, 20);
        $suffix = $extension === '' ? '' : '.' . $extension;

        return mb_strcut($name, 0, static::MAX_FILE_NAME_BYTES - strlen($suffix)) . $suffix;
    }

    protected static function isKnownText(array $knownWords, string $signedBody): bool
    {
        if (blank($signedBody)) {
            return true;
        }

        $signedWords = static::words($signedBody);

        return $signedWords
            && count(array_intersect($signedWords, $knownWords))
                >= count($signedWords) * static::KNOWN_TEXT_SHARE;
    }

    protected static function storeAttachment(Attachment $attachment): ?array
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'imap_');

        if (! $tempPath || file_put_contents($tempPath, $attachment->getContent()) === false) {
            report(new RuntimeException('Failed to write IMAP attachment to temporary file'));

            return null;
        }

        $name = static::cleanFileName($attachment->getName() ?? '') ?: $attachment->getHash();

        return [
            'file_name' => Str::between($name, '=?', '=?'),
            'mime_type' => $attachment->getMimeType(),
            'name' => $name,
            'media' => $tempPath,
            'custom_properties' => [
                'is_inline' => strtolower($attachment->getDisposition() ?? '') === 'inline',
            ],
        ];
    }

    protected static function toUtf8(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8')
                ? $value
                : mb_convert_encoding($value, 'UTF-8', 'UTF-8, Windows-1252, ISO-8859-1');
        }

        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => static::toUtf8($item), $value);
        }

        if ($value instanceof Address) {
            foreach (['personal', 'mailbox', 'host', 'mail', 'full'] as $property) {
                $value->{$property} = static::toUtf8($value->{$property});
            }
        }

        return $value;
    }

    protected static function words(string $body): array
    {
        if (strlen($body) > static::MAX_COMPARED_BYTES) {
            return [];
        }

        $body = preg_replace(
            '/<(style|script)\b[^<]*+(?:<(?!\/\1)[^<]*+)*+(?:<\/\1>|\z)?/i',
            ' ',
            $body
        ) ?? '';

        preg_match_all(
            '/\p{L}{3,}|\p{N}+/u',
            mb_strtolower(html_entity_decode(strip_tags(str_replace('<', ' <', $body)))),
            $words
        );

        return array_unique($words[0]);
    }
}
