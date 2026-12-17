<?php

use FluxErp\Actions\MailMessage\UpdateMailMessageFlags;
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
    $this->mail = Communication::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $this->inbox->getKey(),
        'communication_type_enum' => 'mail',
        'message_uid' => '4711',
        'is_seen' => false,
        'is_flagged' => false,
    ]);
});

function fakeImapStore(?Throwable $failure = null, int $uidValidity = 7): object
{
    $recorder = new class()
    {
        public array $calls = [];
    };

    $response = Mockery::mock(Response::class);
    $response->shouldReceive('validatedData')->andReturn(true);

    $connection = Mockery::mock(ImapProtocol::class);
    $connection->shouldReceive('store')
        ->andReturnUsing(function (...$arguments) use ($recorder, $response, $failure): Response {
            $recorder->calls[] = ['store', ...$arguments];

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

test('sets seen and flagged on the imap server first and then in flux', function (): void {
    $imap = fakeImapStore();

    $mail = UpdateMailMessageFlags::make([
        'id' => $this->mail->getKey(),
        'is_seen' => true,
        'is_flagged' => true,
    ])
        ->validate()
        ->execute();

    expect($imap->calls)->toBe([
        ['open', 'INBOX', true],
        ['store', ['\Seen'], 4711, null, '+', true, IMAP::ST_UID],
        ['store', ['\Flagged'], 4711, null, '+', true, IMAP::ST_UID],
    ])
        ->and($mail->is_seen)->toBeTrue()
        ->and($mail->is_flagged)->toBeTrue()
        ->and($this->mail->fresh())
        ->is_seen->toBeTrue()
        ->is_flagged->toBeTrue();
});

test('removes only the flag that is given', function (): void {
    $this->mail->update(['is_seen' => true, 'is_flagged' => true]);
    $imap = fakeImapStore();

    UpdateMailMessageFlags::make([
        'id' => $this->mail->getKey(),
        'is_seen' => false,
    ])
        ->validate()
        ->execute();

    expect($imap->calls)->toBe([
        ['open', 'INBOX', true],
        ['store', ['\Seen'], 4711, null, '-', true, IMAP::ST_UID],
    ])
        ->and($this->mail->fresh())
        ->is_seen->toBeFalse()
        ->is_flagged->toBeTrue();
});

test('leaves the flags untouched in flux when the imap server refuses them', function (): void {
    fakeImapStore(new ImapServerErrorException('TAG1 NO Permission denied'));

    expect(fn () => UpdateMailMessageFlags::make([
        'id' => $this->mail->getKey(),
        'is_seen' => true,
    ])
        ->validate()
        ->execute()
    )->toThrow(ImapServerErrorException::class);

    expect($this->mail->fresh()->is_seen)->toBeFalse();
});

test('refuses to store flags when the uids of the folder changed', function (): void {
    $imap = fakeImapStore(uidValidity: 8);

    expect(fn () => UpdateMailMessageFlags::make([
        'id' => $this->mail->getKey(),
        'is_seen' => true,
    ])
        ->validate()
        ->execute()
    )->toThrow(RuntimeException::class, 'sync it first');

    expect($imap->calls)->toBe([['open', 'INBOX', true]])
        ->and($this->mail->fresh()->is_seen)->toBeFalse();
});

test('requires at least one flag', function (): void {
    $imap = fakeImapStore();

    expect(fn () => UpdateMailMessageFlags::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class);

    expect($imap->calls)->toBeEmpty();
});

test('refuses a mail that has no uid on the server yet', function (): void {
    $imap = fakeImapStore();
    $this->mail->update(['message_uid' => null]);

    expect(fn () => UpdateMailMessageFlags::make([
        'id' => $this->mail->getKey(),
        'is_seen' => true,
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'not synced with its mail server');

    expect($imap->calls)->toBeEmpty();
});

test('refuses a pop3 mail account', function (): void {
    $imap = fakeImapStore();
    $this->mailAccount->update(['protocol' => 'pop3']);

    expect(fn () => UpdateMailMessageFlags::make([
        'id' => $this->mail->getKey(),
        'is_seen' => true,
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'cannot do this on its mail server');

    expect($imap->calls)->toBeEmpty();
});
