<?php

use FluxErp\Actions\MailMessage\CreateMailMessage;
use FluxErp\Mail\ImapMessage;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use Illuminate\Support\Facades\Exceptions;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\IMAP;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Support\Masks\AttachmentMask;

const SIGNED_TEST_PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";

beforeEach(function (): void {
    $this->importedFiles = [];
});

afterEach(function (): void {
    foreach ($this->importedFiles as $path) {
        @unlink($path);
    }
});

function importMail(string $raw): ImapMessage
{
    [$header, $body] = explode("\r\n\r\n", $raw, 2);

    $protocol = Mockery::mock(ImapProtocol::class);
    $protocol->shouldReceive('content')->andReturnUsing(
        fn (array $ids): Response => Response::empty()->setResult([$ids[0] => $body])
    );

    $client = Mockery::mock(Client::class);
    $client->rfc = 'RFC822';
    $client->shouldReceive('openFolder')->andReturn([]);
    $client->shouldReceive('getConnection')->andReturn($protocol);
    $client->shouldReceive('getDefaultAttachmentMask')->andReturn(AttachmentMask::class);

    $message = Message::fromString($header . "\r\n\r\n");
    $message->setFolderPath('INBOX');
    $message->setSequence(IMAP::ST_UID);
    $message->setFetchOption(IMAP::FT_PEEK);
    $message->parseRawFlags(['\\Seen']);
    $message->setClient($client);

    $imported = ImapMessage::fromImapMessage($message);

    test()->importedFiles = array_merge(
        test()->importedFiles,
        array_column($imported->attachments, 'media')
    );

    return $imported;
}

function mailHeaders(): string
{
    return implode("\r\n", [
        'Message-ID: <signed@example.com>',
        'Date: Mon, 05 Jan 2026 10:00:00 +0000',
        'From: Sender <sender@example.com>',
        'To: Recipient <recipient@example.com>',
        'Subject: Signed mail',
        'MIME-Version: 1.0',
        '',
    ]);
}

function mimePart(string $contentType, string $content, ?string $fileName = null, string $disposition = 'attachment'): string
{
    return 'Content-Type: ' . $contentType . "\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . ($fileName ? 'Content-Disposition: ' . $disposition . '; filename="' . $fileName . "\"\r\n" : '')
        . "\r\n" . chunk_split(base64_encode($content));
}

function multipart(string $subtype, array $parts, string $parameters = ''): string
{
    $boundary = 'b-' . bin2hex(random_bytes(8));

    return 'Content-Type: multipart/' . $subtype . ';' . $parameters . "\r\n boundary=\"" . $boundary . "\"\r\n\r\n"
        . implode('', array_map(fn (string $part): string => '--' . $boundary . "\r\n" . $part . "\r\n", $parts))
        . '--' . $boundary . "--\r\n";
}

function clearSigned(string $entity): string
{
    return multipart(
        'signed',
        [$entity, mimePart('application/pkcs7-signature; name="smime.p7s"', 'signature', 'smime.p7s')],
        ' protocol="application/pkcs7-signature"; micalg="sha-256";'
    );
}

function mailWithSignedFile(string $content, string $body = 'Hello'): string
{
    return mailHeaders() . multipart('mixed', [
        mimePart('text/plain; charset=utf-8', $body),
        mimePart('application/octet-stream; name="smime.p7m"', $content, 'smime.p7m'),
    ]);
}

function invoiceEntity(string $body = 'Hello', string $fileName = 'invoice.pdf'): string
{
    return multipart('mixed', [
        mimePart('text/plain; charset=utf-8', $body),
        mimePart('application/pdf', SIGNED_TEST_PDF, $fileName),
    ]);
}

function cmsCertificate(): array
{
    static $certificate = null;

    if (! $certificate) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $request = openssl_csr_new(['commonName' => 'sender@example.com'], $key);
        $certificate = [openssl_csr_sign($request, null, $key, 1), $key];
    }

    return $certificate;
}

function cmsConvert(string $content, Closure $convert): string
{
    $input = tempnam(sys_get_temp_dir(), 'cms_test_');
    $output = tempnam(sys_get_temp_dir(), 'cms_test_');

    try {
        file_put_contents($input, $content);
        expect($convert($input, $output))->toBeTrue();

        return file_get_contents($output);
    } finally {
        unlink($input);
        unlink($output);
    }
}

function derSigned(string $entity): string
{
    [$certificate, $key] = cmsCertificate();

    return cmsConvert($entity, fn (string $input, string $output): bool => openssl_cms_sign(
        $input,
        $output,
        $certificate,
        $key,
        [],
        OPENSSL_CMS_BINARY,
        OPENSSL_ENCODING_DER
    ));
}

function derEncrypted(string $entity): string
{
    return cmsConvert($entity, fn (string $input, string $output): bool => openssl_cms_encrypt(
        $input,
        $output,
        cmsCertificate()[0],
        [],
        OPENSSL_CMS_BINARY,
        OPENSSL_ENCODING_DER,
        OPENSSL_CIPHER_AES_256_CBC
    ));
}

function attachmentContents(ImapMessage $message): array
{
    return array_map(
        fn (array $attachment): string => file_get_contents($attachment['media']),
        array_column($message->attachments, null, 'name')
    );
}

test('unpacks the files of a clear signed attachment', function (): void {
    $message = importMail(mailWithSignedFile(clearSigned(invoiceEntity())));

    expect(attachmentContents($message))->toBe(['invoice.pdf' => SIGNED_TEST_PDF])
        ->and($message->attachments[0]['file_name'])->toBe('invoice.pdf')
        ->and($message->attachments[0]['mime_type'])->toBe('application/pdf')
        ->and($message->attachments[0]['custom_properties'])->toBe(['is_inline' => false])
        ->and($message->textBody)->toBe('Hello');
});

test('unpacks a multipart that holds a single file', function (): void {
    $entity = multipart('mixed', [mimePart('application/pdf', SIGNED_TEST_PDF, 'invoice.pdf')]);

    expect(attachmentContents(importMail(mailWithSignedFile(clearSigned($entity)))))
        ->toBe(['invoice.pdf' => SIGNED_TEST_PDF]);
});

test('keeps the inline flag of unpacked files', function (): void {
    $entity = multipart('related', [
        mimePart('text/plain; charset=utf-8', 'Hello'),
        mimePart('image/png', 'image', 'logo.png', 'inline'),
    ]);

    expect(importMail(mailWithSignedFile(clearSigned($entity)))->attachments[0])
        ->name->toBe('logo.png')
        ->custom_properties->toBe(['is_inline' => true]);
});

test('unpacks binary signed data', function (): void {
    $message = importMail(mailWithSignedFile(derSigned(invoiceEntity())));

    expect(attachmentContents($message))->toBe(['invoice.pdf' => SIGNED_TEST_PDF]);
});

test('takes files and body from a mail that is signed data as a whole', function (): void {
    $message = importMail(mailHeaders() . mimePart(
        'application/pkcs7-mime; smime-type=signed-data; name="smime.p7m"',
        derSigned(invoiceEntity('Body inside')),
        'smime.p7m'
    ));

    expect(attachmentContents($message))->toBe(['invoice.pdf' => SIGNED_TEST_PDF])
        ->and($message->textBody)->toBe('Body inside');
});

test('unpacks signed data inside signed data', function (): void {
    $inner = mimePart('application/pkcs7-mime; name="smime.p7m"', derSigned(invoiceEntity()), 'smime.p7m');

    expect(attachmentContents(importMail(mailWithSignedFile(clearSigned($inner)))))
        ->toBe(['invoice.pdf' => SIGNED_TEST_PDF]);
});

test('stops unpacking at the depth limit', function (): void {
    $entity = invoiceEntity();

    foreach (range(1, 10) as $ignored) {
        $entity = mimePart('application/pkcs7-mime; name="smime.p7m"', derSigned($entity), 'smime.p7m');
    }

    expect(array_keys(attachmentContents(importMail(mailHeaders() . $entity))))->toBe(['smime.p7m']);
});

test('keeps encrypted data untouched', function (): void {
    Exceptions::fake();
    $encrypted = derEncrypted(invoiceEntity());

    expect(attachmentContents(importMail(mailWithSignedFile($encrypted))))->toBe(['smime.p7m' => $encrypted]);
    Exceptions::assertNothingReported();
});

test('keeps encrypted data found inside a signed attachment', function (): void {
    $encrypted = derEncrypted(invoiceEntity());
    $inner = mimePart('application/pkcs7-mime; name="smime.p7m"', $encrypted, 'smime.p7m');

    expect(attachmentContents(importMail(mailWithSignedFile(clearSigned($inner)))))
        ->toBe(['smime.p7m' => $encrypted]);
});

test('keeps the original attachment when it can not be unpacked', function (string $content): void {
    expect(attachmentContents(importMail(mailWithSignedFile($content))))->toBe(['smime.p7m' => $content]);
})->with([
    'garbage' => fn (): string => 'not a signed mail',
    'truncated der' => fn (): string => substr(derSigned(invoiceEntity()), 0, 200),
    'signed file without mime headers' => fn (): string => derSigned(SIGNED_TEST_PDF),
    'missing boundary' => fn (): string => "Content-Type: multipart/signed\r\n\r\nHello",
    'unsigned mime' => fn (): string => trim(invoiceEntity()),
    'nothing inside' => fn (): string => trim(clearSigned(mimePart('text/plain', ' '))),
    'inner part without a name' => fn (): string => trim(clearSigned(multipart('mixed', [
        mimePart('text/plain', 'Hello'),
        "Content-Disposition: inline\r\n" . mimePart('image/png', 'image'),
    ]))),
    'too many files' => fn (): string => trim(clearSigned(multipart('mixed', array_map(
        fn (int $number): string => mimePart('text/csv', 'data', $number . '.csv'),
        range(1, 101)
    )))),
    'too deeply nested' => fn (): string => trim(clearSigned(array_reduce(
        range(1, 60),
        fn (string $entity): string => multipart('mixed', [mimePart('text/plain', 'Hello'), $entity]),
        invoiceEntity()
    ))),
]);

test('keeps the original attachment next to the files when its text differs from the mail', function (string $text): void {
    $signed = trim(clearSigned(invoiceEntity($text)));
    $message = importMail(mailWithSignedFile($signed));

    expect(attachmentContents($message))->toBe(['smime.p7m' => $signed, 'invoice.pdf' => SIGNED_TEST_PDF])
        ->and($message->textBody)->toBe('Hello');
})->with(['A different text', '12 34', 'Hello 95']);

test('keeps the original attachment next to the files when the text is too large to compare', function (): void {
    $text = str_repeat('abc ', 300000);
    $message = importMail(mailWithSignedFile(clearSigned(invoiceEntity($text)), $text));

    expect(array_column($message->attachments, 'name'))->toBe(['smime.p7m', 'invoice.pdf']);
});

test('compares hostile markup in linear time', function (): void {
    $body = str_repeat('<style></script>', 60000);
    $start = microtime(true);
    $message = importMail(mailWithSignedFile(clearSigned(invoiceEntity('A different text')), $body));

    expect(microtime(true) - $start)->toBeLessThan(3)
        ->and(array_column($message->attachments, 'name'))->toBe(['smime.p7m', 'invoice.pdf']);
});

test('drops the original attachment when the mail repeats its text in another layout', function (): void {
    $message = importMail(mailWithSignedFile(
        clearSigned(multipart('mixed', [
            mimePart('text/html; charset=utf-8', '<style>p { color: red }</style><p>Please find <b>your</b> invoice</p>'),
            mimePart('application/pdf', SIGNED_TEST_PDF, 'invoice.pdf'),
        ])),
        "Please  find\r\nyour invoice"
    ));

    expect(attachmentContents($message))->toBe(['invoice.pdf' => SIGNED_TEST_PDF]);
});

test('keeps the original attachment when unpacking needs more memory than is free', function (): void {
    $signed = trim(clearSigned(multipart('mixed', [
        mimePart('text/plain', 'Hello'),
        mimePart('application/octet-stream', random_bytes(6 * 1024 * 1024), 'large.bin'),
    ])));
    $mail = mailWithSignedFile($signed);
    $memoryLimit = ini_set('memory_limit', (string) (memory_get_usage(true) + 80 * 1024 * 1024));

    try {
        $message = importMail($mail);
    } finally {
        ini_set('memory_limit', $memoryLimit);
    }

    expect(array_column($message->attachments, 'name'))->toBe(['smime.p7m'])
        ->and(md5_file($message->attachments[0]['media']))->toBe(md5($signed));
});

test('stores the unpacked file on the communication', function (): void {
    $folder = MailAccount::factory()->has(MailFolder::factory())->create()->mailFolders->first();
    $message = importMail(mailWithSignedFile(clearSigned(multipart('mixed', [
        mimePart('application/pdf', SIGNED_TEST_PDF, 'invoice.pdf'),
        mimePart('application/pdf', SIGNED_TEST_PDF, str_repeat('a', 400) . '.pdf'),
    ]))));

    $communication = CreateMailMessage::make([
        'mail_account_id' => $folder->mail_account_id,
        'mail_folder_id' => $folder->getKey(),
        'message_id' => $message->messageId,
        'from' => $message->from,
        'communication_type_enum' => 'mail',
        'date' => $message->date->toDateTimeString(),
        'attachments' => $message->attachments,
    ])
        ->validate()
        ->execute();

    expect($communication->getMedia('attachments')->pluck('file_name')->all())
        ->toBe(['invoice.pdf', str_repeat('a', 251) . '.pdf']);
});

test('cleans the names of unpacked files', function (): void {
    $message = importMail(mailWithSignedFile(clearSigned(multipart('mixed', [
        mimePart('application/pdf', SIGNED_TEST_PDF, "../../etc/in\x07voice.pdf"),
        mimePart('application/pdf', SIGNED_TEST_PDF, str_repeat('ä', 400) . '.pdf'),
        mimePart('application/pdf', SIGNED_TEST_PDF, str_repeat('b', 400)),
    ]))));

    [$first, $second, $third] = array_column($message->attachments, 'file_name');

    expect($first)->toEndWith('invoice.pdf')
        ->not->toContain('/')
        ->not->toContain('..')
        ->and(strlen($second))->toBeLessThanOrEqual(255)
        ->and($second)->toEndWith('ä.pdf')
        ->and($third)->toBe(str_repeat('b', 255));
});

test('leaves attachments that are not signed alone', function (): void {
    $message = importMail(mailHeaders() . multipart('mixed', [
        mimePart('text/plain; charset=utf-8', 'Hello'),
        mimePart('application/pdf', SIGNED_TEST_PDF, 'invoice.pdf'),
        mimePart('text/plain', clearSigned(invoiceEntity()), 'example.txt'),
    ]));

    expect(array_keys(attachmentContents($message)))->toBe(['invoice.pdf', 'example.txt']);
});
