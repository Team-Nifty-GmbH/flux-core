<?php

namespace FluxErp\Mail;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use Webklex\PHPIMAP\Attachment;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Part;

class SignedAttachmentUnpacker
{
    protected const int MAX_ATTACHMENTS = 100;

    protected const int MAX_BOUNDARIES = 50;

    protected const int MAX_DEPTH = 5;

    /**
     * @return array{attachments: array<int, Attachment>, text: string, html: string}|null
     */
    public static function unpack(Attachment $attachment): ?array
    {
        if (! static::isSigned($attachment)) {
            return null;
        }

        try {
            $unpacked = static::unpackAttachment($attachment, 1);
        } catch (Throwable $exception) {
            Log::warning('Kept signed mail attachment as it is: ' . $exception->getMessage());

            return null;
        }

        if (! $unpacked
            || count($unpacked['attachments']) > static::MAX_ATTACHMENTS
            || (! $unpacked['attachments'] && blank($unpacked['text']) && blank($unpacked['html']))
        ) {
            return null;
        }

        return $unpacked;
    }

    protected static function extractSignedData(string $content): ?string
    {
        $input = tempnam(sys_get_temp_dir(), 'smime_');
        $output = tempnam(sys_get_temp_dir(), 'smime_');

        try {
            if (! $input || ! $output || file_put_contents($input, $content) === false) {
                throw new RuntimeException('Failed to write signed mail attachment to temporary file');
            }

            $isExtracted = openssl_cms_verify(
                input_filename: $input,
                flags: OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_NOSIGS | OPENSSL_CMS_BINARY,
                content: $output,
                encoding: OPENSSL_ENCODING_DER,
            );

            return $isExtracted ? (file_get_contents($output) ?: null) : null;
        } finally {
            File::delete(array_filter([$input, $output]));
        }
    }

    protected static function hasFreeMemory(string $content): bool
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));

        return $limit < 0
            || strlen($content) * ImapMessageBuilder::PARSE_MEMORY_FACTOR < $limit - memory_get_usage(true);
    }

    protected static function isSignature(Attachment $attachment, Part $part): bool
    {
        return strtolower($attachment->getName() ?? '') === 'smime.p7s'
            || (! $part->name
                && ! $part->filename
                && in_array(
                    strtolower($part->content_type ?? ''),
                    ['application/pkcs7-signature', 'application/x-pkcs7-signature']
                )
            );
    }

    protected static function isSigned(Attachment $attachment): bool
    {
        return Str::endsWith(strtolower($attachment->getName() ?? ''), '.p7m')
            || in_array(
                strtolower($attachment->getContentType() ?? ''),
                ['application/pkcs7-mime', 'application/x-pkcs7-mime', 'multipart/signed']
            );
    }

    protected static function normalizeLineEndings(string $mime): string
    {
        return ltrim(str_contains($mime, "\r\n") ? $mime : str_replace("\n", "\r\n", $mime), "\r\n");
    }

    protected static function unpackAttachment(Attachment $attachment, int $depth): ?array
    {
        $content = $attachment->getContent() ?? '';

        if (! static::hasFreeMemory($content)) {
            return null;
        }

        if (str_starts_with($content, "\x30")) {
            $mime = static::extractSignedData($content);

            return is_null($mime) ? null : static::unpackMime($mime, $attachment, $depth);
        }

        $mime = static::normalizeLineEndings($content);

        if (! preg_match('/^Content-Type:\s*multipart\/signed\b/mi', Str::before($mime, "\r\n\r\n"))) {
            return null;
        }

        return static::unpackMime($mime, $attachment, $depth);
    }

    protected static function unpackMime(string $mime, Attachment $source, int $depth): ?array
    {
        $mime = static::normalizeLineEndings($mime);
        $header = Str::before($mime, "\r\n\r\n");

        if ($depth > static::MAX_DEPTH
            || $header === $mime
            || ! preg_match('/\A[!-9;-~]+:/', $header)
            || ! preg_match('/^Content-Type:/mi', $header)
            || preg_match_all('/boundary\s*=/i', $mime) > static::MAX_BOUNDARIES
        ) {
            return null;
        }

        $message = Message::fromString($mime, $source->getConfig());
        $unpacked = [
            'attachments' => [],
            'text' => $message->getTextBody(),
            'html' => $message->getHtmlBody(),
        ];

        foreach ($message->getStructure()?->parts ?? [] as $part) {
            if (! $part->isAttachment()) {
                if (filled($part->content)
                    && ! in_array(strtolower($part->subtype ?? 'plain'), ['plain', 'html'])
                ) {
                    return null;
                }

                continue;
            }

            $attachment = app(Attachment::class, ['message' => $message, 'part' => $part]);

            if (! $attachment->getSize() || static::isSignature($attachment, $part)) {
                continue;
            }

            $nested = match (true) {
                str_starts_with(strtolower($part->content_type ?? ''), 'multipart/') => static::unpackMime(
                    $part->getHeader()->raw . "\r\n\r\n" . $part->content,
                    $attachment,
                    $depth + 1
                ),
                static::isSigned($attachment) => static::unpackAttachment($attachment, $depth + 1),
                default => null,
            };

            if (! $nested) {
                $unpacked['attachments'][] = $attachment;

                continue;
            }

            array_push($unpacked['attachments'], ...$nested['attachments']);
            $unpacked['text'] = trim($unpacked['text'] . "\n" . $nested['text']);
            $unpacked['html'] = trim($unpacked['html'] . "\n" . $nested['html']);
        }

        return $unpacked;
    }
}
