<?php

use FluxErp\Actions\MailMessage\DeleteMailMessage;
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
    $this->inbox = MailFolder::factory()->for($this->mailAccount)->create(['name' => 'INBOX', 'slug' => 'INBOX']);
    $this->trash = MailFolder::factory()->for($this->mailAccount)->create([
        'name' => 'Trash',
        'slug' => 'Trash',
        'uid_validity' => 7,
        'is_trash' => true,
    ]);
    $this->mail = Communication::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $this->trash->getKey(),
        'communication_type_enum' => 'mail',
        'message_uid' => '4711',
    ]);
});

function fakeImapExpunge(array $capabilities = ['IMAP4rev1', 'UIDPLUS'], ?Throwable $failure = null): object
{
    $recorder = new class()
    {
        public array $calls = [];
    };

    $response = Mockery::mock(Response::class);
    $response->shouldReceive('validatedData')->andReturn(true);

    $capabilityResponse = Mockery::mock(Response::class);
    $capabilityResponse->shouldReceive('validatedData')->andReturn($capabilities);

    $connection = Mockery::mock(ImapProtocol::class);
    $connection->shouldReceive('getCapabilities')->andReturn($capabilityResponse);
    $connection->shouldReceive('store')
        ->andReturnUsing(function (...$arguments) use ($recorder, $response, $failure): Response {
            $recorder->calls[] = ['store', ...$arguments];

            return $failure ? throw $failure : $response;
        });
    $connection->shouldReceive('requestAndResponse')
        ->andReturnUsing(function (...$arguments) use ($recorder, $response): Response {
            $recorder->calls[] = ['request', ...$arguments];

            return $response;
        });

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('openFolder')
        ->andReturnUsing(function (string $path, bool $forceSelect = false) use ($recorder): array {
            $recorder->calls[] = ['open', $path, $forceSelect];

            return ['uidvalidity' => 7];
        });
    $client->shouldReceive('getConnection')->andReturn($connection);
    $client->shouldReceive('connect')->andReturnSelf();
    $client->shouldReceive('disconnect');

    ImapClient::shouldReceive('make')->andReturn($client);

    return $recorder;
}

test('deletes a mail in the trash on the imap server by its uid and then in flux', function (): void {
    $imap = fakeImapExpunge();

    DeleteMailMessage::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute();

    expect($imap->calls)->toBe([
        ['open', 'Trash', true],
        ['store', ['\Deleted'], 4711, null, '+', true, IMAP::ST_UID],
        ['request', 'UID EXPUNGE', ['4711']],
    ])
        ->and(Communication::query()->whereKey($this->mail->getKey())->exists())->toBeFalse();
});

test('deletes a mail in the junk folder', function (): void {
    $junk = MailFolder::factory()->for($this->mailAccount)->create([
        'name' => 'Junk',
        'slug' => 'Junk',
        'is_junk' => true,
    ]);
    $this->mail->update(['mail_folder_id' => $junk->getKey()]);
    fakeImapExpunge();

    DeleteMailMessage::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute();

    expect(Communication::query()->whereKey($this->mail->getKey())->exists())->toBeFalse();
});

test('refuses to delete a mail outside the trash and junk folder', function (): void {
    $imap = fakeImapExpunge();
    $this->mail->update(['mail_folder_id' => $this->inbox->getKey()]);

    expect(fn () => DeleteMailMessage::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'Only mails in the trash or junk folder');

    expect($imap->calls)->toBeEmpty()
        ->and(Communication::query()->whereKey($this->mail->getKey())->exists())->toBeTrue();
});

test('refuses a server without uidplus instead of expunging every deleted mail of the folder', function (): void {
    $imap = fakeImapExpunge(['IMAP4rev1']);

    expect(fn () => DeleteMailMessage::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(RuntimeException::class, 'UIDPLUS');

    expect($imap->calls)->toBe([['open', 'Trash', true]])
        ->and(Communication::query()->whereKey($this->mail->getKey())->exists())->toBeTrue();
});

test('keeps the mail in flux when the imap server refuses the deletion', function (): void {
    fakeImapExpunge(failure: new ImapServerErrorException('TAG1 NO Permission denied'));

    expect(fn () => DeleteMailMessage::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ImapServerErrorException::class);

    expect(Communication::query()->whereKey($this->mail->getKey())->exists())->toBeTrue();
});
