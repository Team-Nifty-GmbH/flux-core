<?php

use FluxErp\Models\Language;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Support\FolderCollection;

test('a folder flagged noselect is synced inactive while its children stay active', function (): void {
    $mailAccount = MailAccount::factory()->create();

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('getDefaultEvents')->andReturn([]);

    $publicFolders = new Folder($client, 'Public Folders', '/', ['\Noselect', '\HasChildren']);
    $publicFolders->setChildren(new FolderCollection([
        new Folder($client, 'Public Folders/Team', '/', ['\HasNoChildren']),
    ]));

    $client->shouldReceive('getFolders')->andReturn(new FolderCollection([
        new Folder($client, 'INBOX', '/', ['\HasNoChildren']),
        $publicFolders,
    ]));

    (new ReflectionProperty(MailAccount::class, 'imapClient'))->setValue($mailAccount, $client);

    $mailAccount->syncFolders();

    expect(
        MailFolder::query()
            ->where('mail_account_id', $mailAccount->getKey())
            ->pluck('is_active', 'slug')
            ->all()
    )->toEqual([
        'INBOX' => true,
        'Public Folders' => false,
        'Public Folders/Team' => true,
    ]);
});

test('an active folder that turns out to be noselect is deactivated on the next folder sync', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $mailFolder = MailFolder::factory()->create([
        'mail_account_id' => $mailAccount->getKey(),
        'name' => 'Public Folders',
        'slug' => 'Public Folders',
        'is_active' => true,
    ]);

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('getDefaultEvents')->andReturn([]);
    $client->shouldReceive('getFolders')->andReturn(new FolderCollection([
        new Folder($client, 'Public Folders', '/', ['\Noselect', '\HasChildren']),
    ]));

    (new ReflectionProperty(MailAccount::class, 'imapClient'))->setValue($mailAccount, $client);

    $mailAccount->syncFolders();

    expect($mailFolder->refresh()->is_active)->toEqual(false);
});

/**
 * @param  array<string, list<string>>  $specialUse  path => attributes the LIST answer carries for it
 */
function syncFoldersFromServer(MailAccount $mailAccount, array $paths, ?array $specialUse = null): void
{
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('getDefaultEvents')->andReturn([]);
    $client->shouldReceive('getFolders')->andReturn(new FolderCollection(
        array_map(fn (string $path) => new Folder($client, $path, '.', ['\HasNoChildren']), $paths)
    ));

    if (! is_null($specialUse)) {
        $client->shouldReceive('getConnection->folders->validatedData')->andReturn(array_map(
            fn (string $path): array => ['delimiter' => '.', 'flags' => ['\HasNoChildren', ...($specialUse[$path] ?? [])]],
            array_combine($paths, $paths)
        ));
    }

    (new ReflectionProperty(MailAccount::class, 'imapClient'))->setValue($mailAccount, $client);

    $mailAccount->syncFolders();
}

test('the folder sync marks an english sent folder', function (): void {
    $mailAccount = MailAccount::factory()->create();

    syncFoldersFromServer($mailAccount, ['INBOX', 'INBOX.Sent Items']);

    expect(
        MailFolder::query()
            ->where('mail_account_id', $mailAccount->getKey())
            ->pluck('is_sent', 'slug')
            ->all()
    )->toEqual([
        'INBOX' => false,
        'INBOX.Sent Items' => true,
    ]);
});

test('the folder sync marks a german sent folder by its name', function (string $name): void {
    Language::factory()->create(['language_code' => 'de']);
    $mailAccount = MailAccount::factory()->create();

    syncFoldersFromServer($mailAccount, ['INBOX', $name]);

    expect(MailFolder::query()->where('mail_account_id', $mailAccount->getKey())->where('is_sent', true)->pluck('slug')->all())
        ->toBe([$name]);
})->with(['Gesendet', 'Gesendete Elemente', 'Gesendete Objekte']);

test('the folder sync marks the folder the server flags as \\Sent, whatever its name', function (): void {
    $mailAccount = MailAccount::factory()->create();

    syncFoldersFromServer($mailAccount, ['INBOX', 'Sent', 'INBOX.Postausgang'], ['INBOX.Postausgang' => ['\\Sent']]);

    expect(MailFolder::query()->where('mail_account_id', $mailAccount->getKey())->where('is_sent', true)->pluck('slug')->all())
        ->toBe(['INBOX.Postausgang']);
});

test('the folder sync falls back to the name when the server flags no folder', function (): void {
    $mailAccount = MailAccount::factory()->create();

    syncFoldersFromServer($mailAccount, ['INBOX', 'Sent Items'], []);

    expect(MailFolder::query()->where('mail_account_id', $mailAccount->getKey())->where('is_sent', true)->pluck('slug')->all())
        ->toBe(['Sent Items']);
});

test('the folder sync keeps a sent folder marked by hand', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $outbox = MailFolder::factory()->create([
        'mail_account_id' => $mailAccount->getKey(),
        'name' => 'Postausgang',
        'slug' => 'Postausgang',
        'is_sent' => true,
    ]);

    syncFoldersFromServer($mailAccount, ['Postausgang', 'Sent']);

    expect($outbox->refresh()->is_sent)->toBeTrue()
        ->and(MailFolder::query()->where('slug', 'Sent')->value('is_sent'))->toBeFalse();
});

test('the folder sync does not mark a sent folder again that was unmarked by hand', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $sent = MailFolder::factory()->create([
        'mail_account_id' => $mailAccount->getKey(),
        'name' => 'Sent',
        'slug' => 'Sent',
        'is_sent' => false,
    ]);

    syncFoldersFromServer($mailAccount, ['Sent']);

    expect($sent->refresh()->is_sent)->toBeFalse();
});

test('stale folders are removed together with their stale subfolders', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $parent = MailFolder::factory()->create(['mail_account_id' => $mailAccount->getKey(), 'slug' => 'Archive']);
    $child = MailFolder::factory()->create([
        'mail_account_id' => $mailAccount->getKey(),
        'parent_id' => $parent->getKey(),
        'slug' => 'Archive/2024',
    ]);
    $grandchild = MailFolder::factory()->create([
        'mail_account_id' => $mailAccount->getKey(),
        'parent_id' => $child->getKey(),
        'slug' => 'Archive/2024/Q1',
    ]);

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('getDefaultEvents')->andReturn([]);
    $client->shouldReceive('getFolders')->andReturn(new FolderCollection([
        new Folder($client, 'INBOX', '/', ['\HasNoChildren']),
    ]));

    (new ReflectionProperty(MailAccount::class, 'imapClient'))->setValue($mailAccount, $client);

    $mailAccount->syncFolders();

    expect(
        MailFolder::query()
            ->where('mail_account_id', $mailAccount->getKey())
            ->pluck('slug')
            ->all()
    )->toBe(['INBOX'])
        ->and(MailFolder::query()->whereKey([$parent->getKey(), $child->getKey(), $grandchild->getKey()])->exists())
        ->toBeFalse();
});

test('the folder sync marks english trash and junk folders', function (array $paths, string $trash, string $junk): void {
    $mailAccount = MailAccount::factory()->create();

    syncFoldersFromServer($mailAccount, $paths);

    $folders = MailFolder::query()->where('mail_account_id', $mailAccount->getKey());

    expect((clone $folders)->where('is_trash', true)->pluck('slug')->all())->toBe([$trash])
        ->and((clone $folders)->where('is_junk', true)->pluck('slug')->all())->toBe([$junk]);
})->with([
    'dovecot' => [['INBOX', 'Trash', 'Junk', 'Archive'], 'Trash', 'Junk'],
    'exchange' => [['INBOX', 'Deleted Items', 'Junk E-Mail'], 'Deleted Items', 'Junk E-Mail'],
    'nested' => [['INBOX', 'INBOX.Deleted Messages', 'INBOX.Spam'], 'INBOX.Deleted Messages', 'INBOX.Spam'],
]);

test('the folder sync marks trash and junk folders that existed before', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $trash = MailFolder::factory()->create(['mail_account_id' => $mailAccount->getKey(), 'name' => 'Trash', 'slug' => 'Trash']);
    $junk = MailFolder::factory()->create(['mail_account_id' => $mailAccount->getKey(), 'name' => 'Junk', 'slug' => 'Junk']);

    syncFoldersFromServer($mailAccount, ['INBOX', 'Trash', 'Junk']);

    expect($trash->refresh()->is_trash)->toBeTrue()
        ->and($junk->refresh()->is_junk)->toBeTrue();
});

test('the folder sync keeps trash and junk folders marked by hand', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $papierkorb = MailFolder::factory()->create([
        'mail_account_id' => $mailAccount->getKey(),
        'name' => 'Papierkorb',
        'slug' => 'Papierkorb',
        'is_trash' => true,
    ]);
    $werbung = MailFolder::factory()->create([
        'mail_account_id' => $mailAccount->getKey(),
        'name' => 'Werbung',
        'slug' => 'Werbung',
        'is_junk' => true,
    ]);

    syncFoldersFromServer($mailAccount, ['Papierkorb', 'Werbung', 'Trash', 'Junk']);

    expect($papierkorb->refresh()->is_trash)->toBeTrue()
        ->and($werbung->refresh()->is_junk)->toBeTrue()
        ->and(MailFolder::query()->where('slug', 'Trash')->value('is_trash'))->toBeFalse()
        ->and(MailFolder::query()->where('slug', 'Junk')->value('is_junk'))->toBeFalse();
});
