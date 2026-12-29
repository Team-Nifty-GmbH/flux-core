<?php

use Carbon\CarbonImmutable;
use FluxErp\Mail\ImapMessage;

test('can be constructed with all properties', function (): void {
    $message = new ImapMessage(
        messageId: '<test@example.com>',
        uid: 42,
        subject: 'Test Subject',
        from: 'sender@example.com',
        to: [['mail' => 'recipient@example.com', 'personal' => 'Recipient']],
        cc: [],
        bcc: [],
        textBody: 'Hello World',
        htmlBody: '<p>Hello World</p>',
        date: CarbonImmutable::parse('2026-01-30 12:00:00'),
        isSeen: false,
        flags: ['recent'],
        attachments: [],
    );

    expect($message->messageId)->toBe('<test@example.com>')
        ->and($message->uid)->toBe(42)
        ->and($message->subject)->toBe('Test Subject')
        ->and($message->from)->toBe('sender@example.com')
        ->and($message->isSeen)->toBeFalse()
        ->and($message->attachments)->toBeEmpty();
});

function imapMessageFrom(
    string $senderFull,
    string $subject,
    string $recipientPersonal,
    array $attachments = [],
    ?string $header = null
): ImapMessage {
    $address = new Webklex\PHPIMAP\Address((object) [
        'personal' => $recipientPersonal,
        'mailbox' => 'recipient',
        'host' => 'example.com',
        'mail' => 'recipient@example.com',
        'full' => $recipientPersonal . ' <recipient@example.com>',
    ]);

    $message = Mockery::mock(Webklex\PHPIMAP\Message::class);
    $message->shouldReceive('parseBody')->andReturnSelf();
    $message->shouldReceive('getHeader')->andReturn($header ? new Webklex\PHPIMAP\Header($header, Webklex\PHPIMAP\Config::make()) : null);
    $message->shouldReceive('getAttachments')->andReturn(new Webklex\PHPIMAP\Support\AttachmentCollection($attachments));
    $message->shouldReceive('getMessageId->toString')->andReturn('<broken@example.com>');
    $message->shouldReceive('getUid')->andReturn(7);
    $message->shouldReceive('getSubject->toString')->andReturn($subject);
    $message->shouldReceive('getFrom')->andReturn([(object) ['full' => $senderFull]]);
    $message->shouldReceive('getTo->toArray')->andReturn([$address]);
    $message->shouldReceive('getCc->toArray')->andReturn([]);
    $message->shouldReceive('getBcc->toArray')->andReturn([]);
    $message->shouldReceive('getTextBody')->andReturn("plain \xFF body");
    $message->shouldReceive('getHtmlBody')->andReturn("<p>\xFE</p>");
    $message->shouldReceive('getDate->toDate')->andReturn(new DateTime('2026-01-30 12:00:00'));
    $message->shouldReceive('hasFlag')->andReturn(false);
    $message->shouldReceive('getFlags->toArray')->andReturn([]);

    return ImapMessage::fromImapMessage($message);
}

test('keeps a sender with broken encoding storable as json', function (): void {
    $message = imapMessageFrom("Ren\xE9 M\xFCller <rene@example.com>", 'Betreff', 'Empfänger');

    expect(mb_check_encoding($message->from, 'UTF-8'))->toBeTrue()
        ->and(json_encode($message->from))->not->toBeFalse();
});

test('makes subject and bodies storable as json', function (): void {
    $message = imapMessageFrom('sender@example.com', "Angebot \xC0\xC1", 'Empfänger');

    expect(mb_check_encoding($message->subject, 'UTF-8'))->toBeTrue()
        ->and(mb_check_encoding($message->textBody, 'UTF-8'))->toBeTrue()
        ->and(mb_check_encoding($message->htmlBody, 'UTF-8'))->toBeTrue();
});

test('converts the address objects the recipients are made of', function (): void {
    $message = imapMessageFrom('sender@example.com', 'Betreff', "K\xF6rner");

    expect('Körner')->toBe($message->to[0]->personal)
        ->and(json_encode($message->to))->not->toBeFalse();
});

test('converts a latin encoded sender instead of dropping the characters', function (): void {
    $message = imapMessageFrom("Ren\xE9 M\xFCller <rene@example.com>", 'Betreff', 'Empfänger');

    expect('René Müller <rene@example.com>')->toBe($message->from);
});

test('leaves a clean message untouched', function (): void {
    $message = imapMessageFrom('René Müller <rene@example.com>', 'Angebot für Sie', 'Empfänger');

    expect($message->from)->toBe('René Müller <rene@example.com>')
        ->and($message->subject)->toBe('Angebot für Sie')
        ->and($message->to[0]->personal)->toBe('Empfänger');
});

test('keeps a message without a from header readable', function (): void {
    $message = Mockery::mock(Webklex\PHPIMAP\Message::class);
    $message->shouldReceive('getHeader')->andReturnNull();
    $message->shouldReceive('parseBody')->andReturnSelf();
    $message->shouldReceive('getAttachments')->andReturn(new Webklex\PHPIMAP\Support\AttachmentCollection());
    $message->shouldReceive('getMessageId->toString')->andReturn('<draft@example.com>');
    $message->shouldReceive('getUid')->andReturn(1);
    $message->shouldReceive('getSubject->toString')->andReturn('Entwurf');
    $message->shouldReceive('getFrom')->andReturn([]);
    $message->shouldReceive('getTo->toArray')->andReturn([]);
    $message->shouldReceive('getCc->toArray')->andReturn([]);
    $message->shouldReceive('getBcc->toArray')->andReturn([]);
    $message->shouldReceive('getTextBody')->andReturn('Entwurfstext');
    $message->shouldReceive('getHtmlBody')->andReturn('<p>Entwurfstext</p>');
    $message->shouldReceive('getDate->toDate')->andReturn(new DateTime('2026-01-30 12:00:00'));
    $message->shouldReceive('hasFlag')->andReturn(false);
    $message->shouldReceive('getFlags->toArray')->andReturn([]);

    expect(ImapMessage::fromImapMessage($message)->from)->toBe('');
});

test('marks inline attachments', function (): void {
    $attachment = fn (string $name, ?string $disposition) => Mockery::mock(Webklex\PHPIMAP\Attachment::class)
        ->shouldReceive('getContent')->andReturn('content')->getMock()
        ->shouldReceive('getName')->andReturn($name)->getMock()
        ->shouldReceive('getMimeType')->andReturn('image/png')->getMock()
        ->shouldReceive('getContentType')->andReturn('image/png')->getMock()
        ->shouldReceive('getDisposition')->andReturn($disposition)->getMock();

    $message = imapMessageFrom('sender@example.com', 'Betreff', 'Empfänger', [
        $attachment('image001.png', 'INLINE'),
        $attachment('receipt.png', 'attachment'),
        $attachment('ATT00001.png', null),
    ]);

    expect(array_column($message->attachments, 'custom_properties', 'name'))->toBe([
        'image001.png' => ['is_inline' => true],
        'receipt.png' => ['is_inline' => false],
        'ATT00001.png' => ['is_inline' => false],
    ]);
});

test('keeps only the authentication results of the receiving server', function (): void {
    $header = implode("\r\n", [
        'Return-Path: <sender@example.com>',
        'Authentication-Results: mx.example.com;',
        "\tdkim=fail header.d=example.com;",
        "\tspf=softfail smtp.mailfrom=sender@example.com",
        'Authentication-Results: sender.example.org; dkim=pass; spf=pass',
        'From: sender@example.com',
        '',
        '',
    ]);

    expect(imapMessageFrom('sender@example.com', 'Subject', 'Recipient', header: $header)->authenticationResults)
        ->toBe('mx.example.com; dkim=fail header.d=example.com; spf=softfail smtp.mailfrom=sender@example.com')
        ->and(imapMessageFrom('sender@example.com', 'Subject', 'Recipient')->authenticationResults)->toBeNull();
});
