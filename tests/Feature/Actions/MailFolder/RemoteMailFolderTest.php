<?php

use FluxErp\Actions\MailFolder\CreateRemoteMailFolder;
use FluxErp\Actions\MailFolder\DeleteRemoteMailFolder;
use FluxErp\Actions\MailFolder\RenameRemoteMailFolder;
use FluxErp\Models\Communication;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use Illuminate\Validation\ValidationException;
use Webklex\IMAP\Facades\Client as ImapClient;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;

beforeEach(function (): void {
    $this->mailAccount = MailAccount::factory()->create(['protocol' => 'imap']);
    $this->inbox = MailFolder::factory()->for($this->mailAccount)->create(['name' => 'INBOX', 'slug' => 'INBOX']);
    $this->projects = MailFolder::factory()->for($this->mailAccount)->create([
        'name' => 'Projects',
        'slug' => 'INBOX.Projects',
        'parent_id' => $this->inbox->getKey(),
    ]);
});

/**
 * @param  array<string, array<int, string>>  $lists  the folder paths the server lists per LIST pattern
 */
function fakeImapFolders(
    ?Throwable $failure = null,
    array $lists = ['' => ['']],
    int $messages = 0,
    string $delimiter = '.',
    ?Throwable $subscribeFailure = null,
): object {
    $recorder = new class()
    {
        public array $calls = [];
    };

    $response = function (mixed $data): Response {
        $response = Mockery::mock(Response::class);
        $response->shouldReceive('validatedData')->andReturn($data);

        return $response;
    };

    $connection = Mockery::mock(ImapProtocol::class);
    $connection->shouldReceive('folders')
        ->andReturnUsing(fn (string $reference, string $pattern): Response => $response(
            collect($lists[$pattern] ?? [])
                ->mapWithKeys(fn (string $path): array => [$path => ['delimiter' => $delimiter, 'flags' => []]])
                ->all()
        ));
    $connection->shouldReceive('folderStatus')
        ->andReturnUsing(function (string $path, array $arguments) use ($recorder, $response, $messages): Response {
            $recorder->calls[] = ['status', $path, $arguments];

            return $response(['messages' => $messages]);
        });

    foreach (['createFolder', 'renameFolder', 'deleteFolder', 'subscribeFolder', 'unsubscribeFolder'] as $method) {
        $connection->shouldReceive($method)
            ->andReturnUsing(
                function (...$arguments) use ($recorder, $response, $failure, $subscribeFailure, $method): Response {
                    $recorder->calls[] = [$method, ...$arguments];
                    $methodFailure = str_contains($method, 'ubscribe') ? $subscribeFailure : $failure;

                    return $methodFailure ? throw $methodFailure : $response(true);
                }
            );
    }

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('getConnection')->andReturn($connection);
    $client->shouldReceive('connect')->andReturnSelf();
    $client->shouldReceive('disconnect');

    ImapClient::shouldReceive('make')->andReturn($client);

    return $recorder;
}

test('creates a folder on the imap server below its parent and then in flux', function (): void {
    $imap = fakeImapFolders();

    $folder = CreateRemoteMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'parent_id' => $this->projects->getKey(),
        'name' => 'Ärger',
    ])
        ->validate()
        ->execute();

    expect($imap->calls)->toBe([
        ['createFolder', 'INBOX.Projects.&AMQ-rger'],
        ['subscribeFolder', 'INBOX.Projects.&AMQ-rger'],
    ])
        ->and($folder)
        ->name->toBe('Ärger')
        ->slug->toBe('INBOX.Projects.&AMQ-rger')
        ->parent_id->toBe($this->projects->getKey())
        ->mail_account_id->toBe($this->mailAccount->getKey());
});

test('creates a top level folder', function (): void {
    $imap = fakeImapFolders();

    $folder = CreateRemoteMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'Archive',
    ])
        ->validate()
        ->execute();

    expect($imap->calls)->toBe([['createFolder', 'Archive'], ['subscribeFolder', 'Archive']])
        ->and($folder->slug)->toBe('Archive');
});

test('refuses a folder name containing the hierarchy delimiter of the server', function (): void {
    $imap = fakeImapFolders();

    expect(fn () => CreateRemoteMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'v1.2',
    ])
        ->validate()
        ->execute()
    )->toThrow(InvalidArgumentException::class);

    expect($imap->calls)->toBeEmpty()
        ->and(MailFolder::query()->where('name', 'v1.2')->exists())->toBeFalse();
});

test('keeps the folder created on the imap server when subscribing it fails', function (): void {
    fakeImapFolders(subscribeFailure: new ImapServerErrorException('TAG1 NO Not allowed'));

    $folder = CreateRemoteMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'Archive',
    ])
        ->validate()
        ->execute();

    expect($folder->slug)->toBe('Archive');
});

test('creates a folder on a server without folder hierarchy', function (): void {
    $imap = fakeImapFolders(delimiter: 'NIL');

    $folder = CreateRemoteMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'v1.2',
    ])
        ->validate()
        ->execute();

    expect($imap->calls[0])->toBe(['createFolder', 'v1.2'])
        ->and($folder->slug)->toBe('v1.2');
});

test('refuses a folder path longer than flux can store before asking the imap server', function (): void {
    $imap = fakeImapFolders();

    expect(fn () => CreateRemoteMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'parent_id' => $this->projects->getKey(),
        'name' => str_repeat('Ä', 100),
    ])
        ->validate()
        ->execute()
    )->toThrow(InvalidArgumentException::class);

    expect($imap->calls)->toBeEmpty();
});

test('creates nothing in flux when the imap server refuses the folder', function (): void {
    fakeImapFolders(new ImapServerErrorException('TAG1 NO Mailbox exists'));

    expect(fn () => CreateRemoteMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'Archive',
    ])
        ->validate()
        ->execute()
    )->toThrow(ImapServerErrorException::class);

    expect(MailFolder::query()->where('name', 'Archive')->exists())->toBeFalse();
});

test('refuses a parent folder of another mail account', function (): void {
    $imap = fakeImapFolders();
    $foreign = MailFolder::factory()->for(MailAccount::factory())->create();

    expect(fn () => CreateRemoteMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'parent_id' => $foreign->getKey(),
        'name' => 'Archive',
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'mail folder of the same mail account');

    expect($imap->calls)->toBeEmpty();
});

test('renames a folder on the imap server and moves the paths of its subfolders in flux', function (): void {
    $child = MailFolder::factory()->for($this->mailAccount)->create([
        'name' => '2026',
        'slug' => 'INBOX.Projects.2026',
        'parent_id' => $this->projects->getKey(),
    ]);
    $grandChild = MailFolder::factory()->for($this->mailAccount)->create([
        'name' => 'Q4',
        'slug' => 'INBOX.Projects.2026.Q4',
        'parent_id' => $child->getKey(),
    ]);
    $imap = fakeImapFolders();

    $folder = RenameRemoteMailFolder::make([
        'id' => $this->projects->getKey(),
        'name' => 'Clients',
    ])
        ->validate()
        ->execute();

    expect($imap->calls)->toBe([
        ['renameFolder', 'INBOX.Projects', 'INBOX.Clients'],
        ['unsubscribeFolder', 'INBOX.Projects'],
        ['subscribeFolder', 'INBOX.Clients'],
        ['unsubscribeFolder', 'INBOX.Projects.2026'],
        ['subscribeFolder', 'INBOX.Clients.2026'],
        ['unsubscribeFolder', 'INBOX.Projects.2026.Q4'],
        ['subscribeFolder', 'INBOX.Clients.2026.Q4'],
    ])
        ->and($folder)
        ->name->toBe('Clients')
        ->slug->toBe('INBOX.Clients')
        ->and($child->fresh())
        ->name->toBe('2026')
        ->slug->toBe('INBOX.Clients.2026')
        ->and($grandChild->fresh()->slug)->toBe('INBOX.Clients.2026.Q4')
        ->and($this->inbox->fresh()->slug)->toBe('INBOX');
});

test('keeps the folder in flux when the imap server refuses the rename', function (): void {
    fakeImapFolders(new ImapServerErrorException('TAG1 NO Mailbox exists'));

    expect(fn () => RenameRemoteMailFolder::make([
        'id' => $this->projects->getKey(),
        'name' => 'Clients',
    ])
        ->validate()
        ->execute()
    )->toThrow(ImapServerErrorException::class);

    expect($this->projects->fresh())
        ->name->toBe('Projects')
        ->slug->toBe('INBOX.Projects');
});

test('refuses to rename the inbox', function (): void {
    $imap = fakeImapFolders();

    expect(fn () => RenameRemoteMailFolder::make([
        'id' => $this->inbox->getKey(),
        'name' => 'Posteingang',
    ])
        ->validate()
        ->execute()
    )->toThrow(InvalidArgumentException::class);

    expect($imap->calls)->toBeEmpty();
});

test('refuses to rename or delete the sent, trash and junk folder', function (string $flag): void {
    $imap = fakeImapFolders();
    $this->projects->update([$flag => true]);

    expect(fn () => RenameRemoteMailFolder::make([
        'id' => $this->projects->getKey(),
        'name' => 'Clients',
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'sent, trash or junk folder')
        ->and(fn () => DeleteRemoteMailFolder::make(['id' => $this->projects->getKey()])
            ->validate()
            ->execute()
        )->toThrow(ValidationException::class, 'sent, trash or junk folder');

    expect($imap->calls)->toBeEmpty();
})->with(['is_sent', 'is_trash', 'is_junk']);

test('deletes an empty folder on the imap server and then in flux', function (): void {
    $imap = fakeImapFolders();

    DeleteRemoteMailFolder::make(['id' => $this->projects->getKey()])
        ->validate()
        ->execute();

    expect($imap->calls)->toBe([
        ['status', 'INBOX.Projects', ['MESSAGES']],
        ['deleteFolder', 'INBOX.Projects'],
        ['unsubscribeFolder', 'INBOX.Projects'],
    ])
        ->and(MailFolder::query()->whereKey($this->projects->getKey())->exists())->toBeFalse();
});

test('refuses to delete a folder that still holds mails on the imap server', function (): void {
    $imap = fakeImapFolders(messages: 3);

    expect(fn () => DeleteRemoteMailFolder::make(['id' => $this->projects->getKey()])
        ->validate()
        ->execute()
    )->toThrow(RuntimeException::class, 'still holds');

    expect($imap->calls)->toBe([['status', 'INBOX.Projects', ['MESSAGES']]])
        ->and(MailFolder::query()->whereKey($this->projects->getKey())->exists())->toBeTrue();
});

test('refuses to delete a folder that has subfolders on the imap server', function (): void {
    $imap = fakeImapFolders(lists: ['' => [''], 'INBOX.Projects.%' => ['INBOX.Projects.Old']]);

    expect(fn () => DeleteRemoteMailFolder::make(['id' => $this->projects->getKey()])
        ->validate()
        ->execute()
    )->toThrow(RuntimeException::class, 'still holds');

    expect(collect($imap->calls)->pluck(0)->all())->not->toContain('deleteFolder');
});

test('refuses to delete a folder with mails or subfolders in flux', function (): void {
    $imap = fakeImapFolders();
    Communication::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $this->projects->getKey(),
        'communication_type_enum' => 'mail',
    ]);

    expect(fn () => DeleteRemoteMailFolder::make(['id' => $this->projects->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'still holds mails or subfolders')
        ->and(fn () => DeleteRemoteMailFolder::make(['id' => $this->inbox->getKey()])
            ->validate()
            ->execute()
        )->toThrow(ValidationException::class, 'still holds mails or subfolders');

    expect($imap->calls)->toBeEmpty();
});
