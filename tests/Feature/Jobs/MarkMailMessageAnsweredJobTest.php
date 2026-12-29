<?php

use FluxErp\Actions\MailMessage\SendMail;
use FluxErp\Jobs\MarkMailMessageAnsweredJob;
use FluxErp\Models\Communication;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use Illuminate\Support\Facades\Queue;
use Webklex\IMAP\Facades\Client as ImapClient;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\IMAP;

beforeEach(function (): void {
    $this->mailAccount = MailAccount::factory()->create(['protocol' => 'imap']);
    $this->inbox = MailFolder::factory()->for($this->mailAccount)->create(['name' => 'INBOX', 'slug' => 'INBOX']);
    $this->answered = Communication::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $this->inbox->getKey(),
        'communication_type_enum' => 'mail',
        'message_id' => '<question-4711@example.com>',
        'message_uid' => '4711',
    ]);
});

function fakeImapAnswered(): object
{
    $recorder = new class()
    {
        public array $calls = [];
    };

    $response = Mockery::mock(Response::class);
    $response->shouldReceive('validatedData')->andReturn(true);

    $connection = Mockery::mock(ImapProtocol::class);
    $connection->shouldReceive('store')
        ->andReturnUsing(function (...$arguments) use ($recorder, $response): Response {
            $recorder->calls[] = ['store', ...$arguments];

            return $response;
        });

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('openFolder')
        ->andReturnUsing(function (string $path, bool $forceSelect = false) use ($recorder): array {
            $recorder->calls[] = ['open', $path, $forceSelect];

            return [];
        });
    $client->shouldReceive('getConnection')->andReturn($connection);
    $client->shouldReceive('connect')->andReturnSelf();
    $client->shouldReceive('disconnect');

    ImapClient::shouldReceive('make')->andReturn($client);

    return $recorder;
}

test('a sent reply marks the answered mail as answered on its mail server', function (): void {
    Queue::fake([MarkMailMessageAnsweredJob::class]);

    SendMail::make([
        'to' => ['customer@example.com'],
        'subject' => 'Re: Question',
        'html_body' => '<p>Answer</p>',
        'reply_to_communication_id' => $this->answered->getKey(),
    ])
        ->validate()
        ->execute();

    Queue::assertPushed(
        MarkMailMessageAnsweredJob::class,
        fn (MarkMailMessageAnsweredJob $job): bool => $job->communication->is($this->answered)
    );
});

test('a sent mail that answers nothing marks no mail as answered', function (): void {
    Queue::fake([MarkMailMessageAnsweredJob::class]);

    SendMail::make([
        'to' => ['customer@example.com'],
        'subject' => 'Question',
        'html_body' => '<p>Question</p>',
    ])
        ->validate()
        ->execute();

    Queue::assertNotPushed(MarkMailMessageAnsweredJob::class);
});

test('sets the answered flag on the imap server', function (): void {
    $imap = fakeImapAnswered();

    MarkMailMessageAnsweredJob::dispatchSync($this->answered);

    expect($imap->calls)->toBe([
        ['open', 'INBOX', true],
        ['store', ['\Answered'], 4711, null, '+', true, IMAP::ST_UID],
    ]);
});

test('skips a mail that is not on an imap server', function (): void {
    $imap = fakeImapAnswered();
    $this->answered->update(['message_uid' => null]);
    $popAccount = MailAccount::factory()->create(['protocol' => 'pop3']);
    $popMail = Communication::factory()->create([
        'mail_account_id' => $popAccount->getKey(),
        'mail_folder_id' => MailFolder::factory()->for($popAccount)->create()->getKey(),
        'communication_type_enum' => 'mail',
        'message_uid' => '12',
    ]);

    MarkMailMessageAnsweredJob::dispatchSync($this->answered);
    MarkMailMessageAnsweredJob::dispatchSync($popMail);

    expect($imap->calls)->toBeEmpty();
});
