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
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\IMAP;

beforeEach(function (): void {
    $this->mailAccount = MailAccount::factory()->create(['protocol' => 'imap']);
    $this->inbox = MailFolder::factory()->for($this->mailAccount)->create([
        'name' => 'INBOX',
        'slug' => 'INBOX',
        'uid_validity' => 7,
    ]);
    $this->junk = MailFolder::factory()->for($this->mailAccount)->create(['name' => 'Junk', 'slug' => 'Junk']);
    $this->mail = Communication::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $this->inbox->getKey(),
        'communication_type_enum' => 'mail',
        'message_uid' => '4711',
    ]);
});

/**
 * @param  array<int, string>  $answer  the raw lines the server answers the UID MOVE with
 */
function fakeImapMove(
    ?Throwable $failure = null,
    array $answer = ["* OK [COPYUID 7 4711 233] Moved UIDs.\r\n", "TAG1 OK Move completed.\r\n"],
    int $uidValidity = 7,
): object {
    $recorder = new class()
    {
        public array $calls = [];
    };

    $response = Mockery::mock(Response::class);
    $response->shouldReceive('validatedData')->andReturn($answer);

    $connection = Mockery::mock(ImapProtocol::class);
    $connection->shouldReceive('moveMessage')
        ->andReturnUsing(function (...$arguments) use ($recorder, $response, $failure): Response {
            $recorder->calls[] = ['move', ...$arguments];

            return $failure ? throw $failure : $response;
        });

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('openFolder')
        ->andReturnUsing(function (string $path, bool $forceSelect = false) use ($recorder, $uidValidity): array {
            $recorder->calls[] = ['open', $path, $forceSelect];

            return ['uidvalidity' => $uidValidity];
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
        ['open', 'INBOX', true],
        ['move', 'Junk', 4711, null, IMAP::ST_UID],
    ])
        ->and($moved->mail_folder_id)->toBe($this->junk->getKey())
        ->and($moved->message_uid)->toBe('233')
        ->and($this->mail->fresh()->mail_folder_id)->toBe($this->junk->getKey());
});

test('leaves the mail untouched in flux when the imap server refuses the move', function (): void {
    $imap = fakeImapMove(new ImapServerErrorException('TAG1 NO [TRYCREATE] Mailbox does not exist'));

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ImapServerErrorException::class);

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

test('leaves the mail untouched in flux when the server does not confirm the move', function (): void {
    // A UID MOVE of a uid that is gone on the server answers OK without COPYUID.
    $imap = fakeImapMove(answer: ["TAG1 OK No messages found.\r\n"]);

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(RuntimeException::class, 'did not confirm');

    expect($imap->calls)->toHaveCount(2)
        ->and($this->mail->fresh())
        ->mail_folder_id->toBe($this->inbox->getKey())
        ->message_uid->toBe('4711');
});

test('refuses to move by a uid that belongs to an older uidvalidity', function (): void {
    $imap = fakeImapMove(uidValidity: 8);

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(RuntimeException::class, 'sync it first');

    expect($imap->calls)->toBe([['open', 'INBOX', true]])
        ->and($this->mail->fresh()->mail_folder_id)->toBe($this->inbox->getKey());
});

test('refuses a mail account paused after failed logins', function (): void {
    $imap = fakeImapMove();
    $this->mailAccount->update(['failed_logins' => MailAccount::MAX_FAILED_LOGINS]);

    expect(fn () => MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'paused');

    expect($imap->calls)->toBeEmpty()
        ->and($this->mail->fresh()->mail_folder_id)->toBe($this->inbox->getKey());
});

test('keeps the highest uid of the source folder, so the next sync does not fetch it again', function (
    ?int $lastSkippedUid,
    int $expected
): void {
    fakeImapMove();
    $this->inbox->update(['last_skipped_uid' => $lastSkippedUid]);

    MoveMailMessage::make([
        'id' => $this->mail->getKey(),
        'mail_folder_id' => $this->junk->getKey(),
    ])
        ->validate()
        ->execute();

    expect((int) $this->inbox->fresh()->last_skipped_uid)->toBe($expected)
        ->and($this->junk->fresh()->last_skipped_uid)->toBeNull();
})->with([
    'no uid kept yet' => [null, 4711],
    'lower uid kept' => [4000, 4711],
    'higher uid kept' => [5000, 5000],
]);
