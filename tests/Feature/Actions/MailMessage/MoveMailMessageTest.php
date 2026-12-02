<?php

use FluxErp\Actions\MailMessage\MoveMailMessage;
use FluxErp\Contracts\MailSyncDriver;
use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\Communication;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use Illuminate\Validation\ValidationException;
use Webklex\IMAP\Facades\Client as ImapClient;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\ResponseException;
use Webklex\PHPIMAP\IMAP;

beforeEach(function (): void {
    $this->mailAccount = MailAccount::factory()->create(['protocol' => 'imap']);
    $this->inbox = MailFolder::factory()->for($this->mailAccount)->create(['name' => 'INBOX', 'slug' => 'INBOX']);
    $this->junk = MailFolder::factory()->for($this->mailAccount)->create(['name' => 'Junk', 'slug' => 'Junk']);
    $this->mail = Communication::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $this->inbox->getKey(),
        'communication_type_enum' => 'mail',
        'message_uid' => '4711',
    ]);
});

function fakeImapMove(?Throwable $failure = null): object
{
    $recorder = new class()
    {
        public array $calls = [];
    };

    $response = Mockery::mock(Response::class);
    $failure
        ? $response->shouldReceive('validatedData')->andThrow($failure)
        : $response->shouldReceive('validatedData')->andReturn(true);

    $connection = Mockery::mock(ImapProtocol::class);
    $connection->shouldReceive('moveMessage')
        ->andReturnUsing(function (...$arguments) use ($recorder, $response): Response {
            $recorder->calls[] = ['move', ...$arguments];

            return $response;
        });

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('openFolder')
        ->andReturnUsing(function (string $path) use ($recorder): array {
            $recorder->calls[] = ['open', $path];

            return [];
        });
    $client->shouldReceive('getConnection')->andReturn($connection);
    $client->shouldReceive('connect')->andReturnSelf();
    $client->shouldReceive('disconnect');

    ImapClient::shouldReceive('make')->andReturn($client);

    return $recorder;
}

test('moves the mail on the imap server first and then into the target folder in flux', function (): void {
    $imap = fakeImapMove();

    $moved = MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute();

    expect($imap->calls)->toBe([
        ['open', 'INBOX'],
        ['move', 'Junk', 4711, null, IMAP::ST_UID],
    ])
        ->and($moved->mail_folder_id)->toBe($this->junk->getKey())
        ->and($moved->message_uid)->toBeNull()
        ->and($this->mail->fresh()->mail_folder_id)->toBe($this->junk->getKey());
});

test('leaves the mail untouched in flux when the imap server refuses the move', function (): void {
    $imap = fakeImapMove(new ResponseException('NO [TRYCREATE] Mailbox does not exist'));

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ResponseException::class);

    expect($imap->calls)->toHaveCount(2)
        ->and($this->mail->fresh())
        ->mail_folder_id->toBe($this->inbox->getKey())
        ->message_uid->toBe('4711');
});

test('refuses a target folder of another mail account', function (): void {
    $imap = fakeImapMove();
    $foreignFolder = MailFolder::factory()->for(MailAccount::factory())->create();

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $foreignFolder->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'mail folder of the same mail account');

    expect($imap->calls)->toBeEmpty()
        ->and($this->mail->fresh()->mail_folder_id)->toBe($this->inbox->getKey());
});

test('refuses to move a mail into the folder it is already in', function (): void {
    $imap = fakeImapMove();

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->inbox->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'already in this mail folder');

    expect($imap->calls)->toBeEmpty();
});

test('refuses a mail that has no uid on the server yet', function (): void {
    $imap = fakeImapMove();
    $this->mail->update(['message_uid' => null]);

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'not synced');

    expect($imap->calls)->toBeEmpty()
        ->and($this->mail->fresh()->mail_folder_id)->toBe($this->inbox->getKey());
});

test('refuses a pop3 account because pop3 knows no folders', function (): void {
    $this->mailAccount->update(['protocol' => 'pop3']);
    $imap = fakeImapMove();

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'cannot move mails');

    expect($imap->calls)->toBeEmpty()
        ->and($this->mail->fresh()->mail_folder_id)->toBe($this->inbox->getKey());
});

test('refuses a mail account whose driver cannot move mails', function (): void {
    app(MailDriverManager::class)->extend('readonly', fn () => new class() implements MailSyncDriver
    {
        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void {}

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    });
    $this->mailAccount->update(['protocol' => 'readonly']);

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'cannot move mails');

    expect($this->mail->fresh()->mail_folder_id)->toBe($this->inbox->getKey());
});
