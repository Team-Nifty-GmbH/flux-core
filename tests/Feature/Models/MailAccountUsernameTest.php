<?php

use FluxErp\Livewire\Settings\MailAccounts;
use FluxErp\Models\MailAccount;
use Livewire\Livewire;
use Webklex\IMAP\Facades\Client as ImapClient;
use Webklex\PHPIMAP\Client;

function imapClientLoggingInAs(string $username): void
{
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('connect')->andReturnSelf();

    ImapClient::shouldReceive('make')
        ->once()
        ->withArgs(fn (array $config): bool => $config['username'] === $username)
        ->andReturn($client);
}

test('the mailbox signs in with its email address when no username is set', function (): void {
    $mailAccount = MailAccount::factory()->create([
        'email' => 'info@example.com',
        'host' => 'imap.example.com',
    ]);

    imapClientLoggingInAs('info@example.com');

    $mailAccount->connect();
});

test('the mailbox signs in with the username when one is set', function (): void {
    $mailAccount = MailAccount::factory()->create([
        'email' => 'info@example.com',
        'username' => 'EXAMPLE\\service',
        'host' => 'imap.example.com',
    ]);

    imapClientLoggingInAs('EXAMPLE\\service');

    $mailAccount->connect();
});

test('the username is saved from the mail account form', function (): void {
    Livewire::test(MailAccounts::class)
        ->set('mailAccount.name', 'Info')
        ->set('mailAccount.protocol', 'imap')
        ->set('mailAccount.email', 'info@example.com')
        ->set('mailAccount.username', 'EXAMPLE\\service')
        ->set('mailAccount.password', 'secret')
        ->set('mailAccount.host', 'imap.example.com')
        ->call('save')
        ->assertHasNoErrors();

    expect(MailAccount::query()->where('email', 'info@example.com')->value('username'))
        ->toBe('EXAMPLE\\service');
});
