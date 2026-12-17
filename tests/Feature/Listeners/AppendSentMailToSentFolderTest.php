<?php

use Carbon\CarbonImmutable;
use FluxErp\Actions\MailMessage\SendMail;
use FluxErp\Jobs\AppendMailToSentFolderJob;
use FluxErp\Mail\ImapMessage;
use FluxErp\Mail\ImapMessageBuilder;
use FluxErp\Models\Communication;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use Illuminate\Support\Facades\Queue;
use Webklex\IMAP\Facades\Client as ImapClient;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ProtocolInterface;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Message;

function imapResponse(array $data = []): Response
{
    $response = Mockery::mock(Response::class);
    $response->shouldReceive('validatedData')->andReturn($data);

    return $response;
}

function fakeImapServer(): ProtocolInterface
{
    $connection = Mockery::mock(ProtocolInterface::class);

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect')->andReturnSelf();
    $client->shouldReceive('disconnect');
    $client->shouldReceive('getDefaultEvents')->andReturn([]);
    $client->shouldReceive('getConnection')->andReturn($connection);

    ImapClient::shouldReceive('make')->andReturn($client);

    return $connection;
}

function sentFolder(MailAccount $mailAccount, string $slug = 'Sent'): MailFolder
{
    return MailFolder::factory()->create([
        'mail_account_id' => $mailAccount->getKey(),
        'name' => $slug,
        'slug' => $slug,
        'is_sent' => true,
    ]);
}

function sendFluxMail(array $data = []): array
{
    return SendMail::make(array_merge([
        'to' => ['customer@example.com'],
        'subject' => 'Payment reminder',
        'html_body' => '<p>Please pay</p>',
    ], $data))
        ->validate()
        ->execute();
}

beforeEach(function (): void {
    config([
        'mail.default' => 'array',
        'mail.from.address' => 'invoice@example.com',
        'queue.default' => 'sync',
    ]);

    $this->mailAccount = MailAccount::factory()->create([
        'email' => 'invoice@example.com',
        'smtp_email' => 'invoice@example.com',
        'smtp_mailer' => 'array',
    ]);
});

test('a mail sent through a mail account lands in its sent folder', function (): void {
    $connection = fakeImapServer();
    sentFolder($this->mailAccount, 'INBOX.Postausgang');

    $raw = null;
    $connection->shouldReceive('appendMessage')
        ->once()
        ->withArgs(function (string $folder, string $message, ?array $flags) use (&$raw): bool {
            $raw = $message;

            return $folder === 'INBOX.Postausgang' && $flags === ['\Seen'];
        })
        ->andReturn(imapResponse());

    expect(sendFluxMail(['mail_account_id' => $this->mailAccount->getKey()]))->toHaveKey('success', true);

    $communication = Communication::query()->latest('id')->first();

    expect($communication->mail_account_id)->toBe($this->mailAccount->getKey())
        ->and($communication->message_id)->not->toBeEmpty()
        ->and($raw)->toContain('Message-ID: <' . $communication->message_id . '>');
});

test('a mail from the default mailer lands in the sent folder of the account with that address', function (): void {
    $connection = fakeImapServer();
    sentFolder($this->mailAccount, 'Gesendete Objekte');
    $connection->shouldReceive('appendMessage')
        ->once()
        ->withArgs(fn (string $folder) => $folder === 'Gesendete Objekte')
        ->andReturn(imapResponse());

    expect(sendFluxMail())->toHaveKey('success', true)
        ->and(Communication::query()->latest('id')->value('mail_account_id'))->toBe($this->mailAccount->getKey());
});

test('a mailbox without a sent folder only sends', function (): void {
    MailFolder::factory()->create(['mail_account_id' => $this->mailAccount->getKey(), 'is_sent' => false]);

    ImapClient::shouldReceive('make')->never();

    expect(sendFluxMail())->toHaveKey('success', true);
});

test('a failing append does not fail the send', function (): void {
    $connection = fakeImapServer();
    sentFolder($this->mailAccount);
    $connection->shouldReceive('appendMessage')->once()->andThrow(new RuntimeException('quota exceeded'));

    expect(sendFluxMail(['mail_account_id' => $this->mailAccount->getKey()]))->toHaveKey('success', true);
});

test('a mail from an address without a mail account is not appended', function (): void {
    config(['mail.from.address' => 'noreply@example.com']);

    ImapClient::shouldReceive('make')->never();

    expect(sendFluxMail())->toHaveKey('success', true)
        ->and(Communication::query()->latest('id')->value('mail_account_id'))->toBeNull();
});

test('an unreachable imap server does not fail the send', function (): void {
    sentFolder($this->mailAccount);
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect')->once()->andThrow(new ConnectionFailedException('connection refused'));
    ImapClient::shouldReceive('make')->andReturn($client);

    expect(sendFluxMail(['mail_account_id' => $this->mailAccount->getKey()]))->toHaveKey('success', true);
});

test('the copy goes to the mail account the mail was sent with', function (): void {
    Queue::fake();

    $sharedAccount = MailAccount::factory()->create([
        'email' => 'accounting@example.com',
        'smtp_email' => 'invoice@example.com',
        'smtp_mailer' => 'array',
    ]);

    sendFluxMail(['mail_account_id' => $sharedAccount->getKey()]);

    expect(Communication::query()->latest('id')->value('mail_account_id'))->toBe($sharedAccount->getKey());
    Queue::assertPushed(
        AppendMailToSentFolderJob::class,
        fn (AppendMailToSentFolderJob $job) => $job->mailAccount->is($sharedAccount)
    );
});

test('the sync recognizes the appended copy as the sent communication', function (): void {
    Queue::fake();

    sendFluxMail();

    $raw = null;
    Queue::assertPushed(AppendMailToSentFolderJob::class, function (AppendMailToSentFolderJob $job) use (&$raw): bool {
        $raw = $job->message;

        return true;
    });

    $sentFolder = MailFolder::factory()->create(['mail_account_id' => $this->mailAccount->getKey()]);

    $builder = new class($sentFolder) extends ImapMessageBuilder
    {
        public function push(ImapMessage $message): static
        {
            $this->messages->push($message);

            return $this;
        }
    };

    $builder->push(new ImapMessage(
        messageId: Message::fromString($raw)->getMessageId()->toString(),
        uid: 7,
        subject: 'Payment reminder',
        from: 'invoice@example.com',
        to: [],
        cc: [],
        bcc: [],
        textBody: null,
        htmlBody: null,
        date: CarbonImmutable::now(),
        isSeen: true,
        flags: [],
        attachments: [],
    ))
        ->store();

    $communications = Communication::query()->where('mail_account_id', $this->mailAccount->getKey())->get();

    expect($communications)->toHaveCount(1)
        ->and($communications->first()->mail_folder_id)->toBe($sentFolder->getKey())
        ->and($communications->first()->message_uid)->toBe('7');
});

test('a mail sent through a graph account is not appended over imap', function (): void {
    Queue::fake();

    $graphAccount = MailAccount::factory()->create([
        'protocol' => 'msgraph',
        'email' => 'graph@example.com',
        'smtp_email' => 'graph@example.com',
        'smtp_mailer' => 'array',
    ]);
    sentFolder($graphAccount);

    expect(sendFluxMail(['mail_account_id' => $graphAccount->getKey()]))->toHaveKey('success', true);

    Queue::assertNotPushed(AppendMailToSentFolderJob::class);
});

test('sending through a graph account does not count failed logins', function (): void {
    $graphAccount = MailAccount::factory()->create([
        'protocol' => 'msgraph',
        'email' => 'graph@example.com',
        'smtp_email' => 'graph@example.com',
        'smtp_mailer' => 'array',
    ]);
    sentFolder($graphAccount);
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect')->andThrow(new AuthFailedException('invalid credentials'));
    ImapClient::shouldReceive('make')->andReturn($client);

    foreach (range(1, MailAccount::MAX_FAILED_LOGINS) as $ignored) {
        expect(sendFluxMail(['mail_account_id' => $graphAccount->getKey()]))->toHaveKey('success', true);
    }

    expect($graphAccount->refresh()->failed_logins)->toBe(0)
        ->and($graphAccount->isSyncPaused())->toBeFalse();
});

test('a queued copy for a graph account does not count failed logins', function (): void {
    $graphAccount = MailAccount::factory()->create(['protocol' => 'msgraph']);
    sentFolder($graphAccount);

    ImapClient::shouldReceive('make')->never();

    (new AppendMailToSentFolderJob($graphAccount, 'raw message'))->handle();

    expect($graphAccount->refresh()->failed_logins)->toBe(0);
});

test('a failing imap login while appending still counts as failed login', function (): void {
    sentFolder($this->mailAccount);
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect')->once()->andThrow(new AuthFailedException('invalid credentials'));
    ImapClient::shouldReceive('make')->andReturn($client);

    expect(sendFluxMail(['mail_account_id' => $this->mailAccount->getKey()]))->toHaveKey('success', true)
        ->and($this->mailAccount->refresh()->failed_logins)->toBe(1);
});

test('a failing queue after delivery does not report the mail as failed', function (): void {
    config()->set('scout.queue', false);
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('redis is down'));

    expect(sendFluxMail())->toHaveKey('success', true);
});
