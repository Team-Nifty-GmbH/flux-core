<?php

use FluxErp\Actions\MailAccount\DiscoverMailAccountSettings;
use FluxErp\Livewire\Forms\Settings\MailSettingsForm;
use FluxErp\Livewire\Settings\MailAccounts;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use FluxErp\Models\Tenant;
use Livewire\Livewire;

function fakeMailServerDiscovery(?array $result): void
{
    $fake = new class() extends DiscoverMailAccountSettings
    {
        public static ?array $fakeResult = null;

        public function performAction(): ?array
        {
            return self::$fakeResult;
        }
    };

    $fake::$fakeResult = $result;

    app()->bind(DiscoverMailAccountSettings::class, $fake::class);
}

function discoveredMailSettings(): array
{
    return [
        'host' => 'imap.example.com',
        'port' => 143,
        'encryption' => 'tls',
        'smtp_host' => 'smtp.example.com',
        'smtp_port' => 465,
        'smtp_encryption' => 'ssl',
        'smtp_user' => 'john@example.com',
        'source' => 'autoconfig.example.com',
    ];
}

test('renders successfully', function (): void {
    Livewire::test(MailAccounts::class)
        ->assertOk();
});

test('discover settings overwrites both blocks', function (): void {
    fakeMailServerDiscovery(discoveredMailSettings());

    Livewire::test(MailAccounts::class)
        ->set('mailAccount.email', 'john@example.com')
        ->set('mailAccount.host', 'old.example.com')
        ->set('mailAccount.smtp_host', 'old-smtp.example.com')
        ->call('discoverSettings')
        ->assertOk()
        ->assertSet('mailAccount.host', 'imap.example.com')
        ->assertSet('mailAccount.port', 143)
        ->assertSet('mailAccount.encryption', 'tls')
        ->assertSet('mailAccount.smtp_host', 'smtp.example.com')
        ->assertSet('mailAccount.smtp_port', 465)
        ->assertSet('mailAccount.smtp_encryption', 'ssl')
        ->assertSet('mailAccount.smtp_user', 'john@example.com')
        ->assertDispatched('ts-ui:toast', fn (string $name, array $params) => $params['type'] === 'success');
});

test('discover settings only empty keeps a filled block', function (): void {
    fakeMailServerDiscovery(discoveredMailSettings());

    Livewire::test(MailAccounts::class)
        ->set('mailAccount.email', 'john@example.com')
        ->set('mailAccount.host', 'own.example.com')
        ->call('discoverSettings', true)
        ->assertOk()
        ->assertSet('mailAccount.host', 'own.example.com')
        ->assertSet('mailAccount.port', 993)
        ->assertSet('mailAccount.encryption', 'ssl')
        ->assertSet('mailAccount.smtp_host', 'smtp.example.com')
        ->assertSet('mailAccount.smtp_port', 465)
        ->assertSet('mailAccount.smtp_encryption', 'ssl')
        ->assertSet('mailAccount.smtp_user', 'john@example.com');
});

test('discover settings only empty fills the imap block when smtp is set', function (): void {
    fakeMailServerDiscovery(discoveredMailSettings());

    Livewire::test(MailAccounts::class)
        ->set('mailAccount.email', 'john@example.com')
        ->set('mailAccount.smtp_host', 'own-smtp.example.com')
        ->call('discoverSettings', true)
        ->assertSet('mailAccount.host', 'imap.example.com')
        ->assertSet('mailAccount.port', 143)
        ->assertSet('mailAccount.smtp_host', 'own-smtp.example.com')
        ->assertSet('mailAccount.smtp_port', 587)
        ->assertSet('mailAccount.smtp_user', null);
});

test('discover settings warns when nothing is found', function (): void {
    fakeMailServerDiscovery(null);

    Livewire::test(MailAccounts::class)
        ->set('mailAccount.email', 'john@example.com')
        ->call('discoverSettings')
        ->assertOk()
        ->assertSet('mailAccount.host', null)
        ->assertDispatched('ts-ui:toast', fn (string $name, array $params) => $params['type'] === 'warning');
});

test('discover settings does nothing for an invalid email', function (): void {
    fakeMailServerDiscovery(discoveredMailSettings());

    Livewire::test(MailAccounts::class)
        ->set('mailAccount.email', 'not-an-email')
        ->call('discoverSettings', true)
        ->assertOk()
        ->assertSet('mailAccount.host', null)
        ->assertSet('mailAccount.smtp_host', null);
});

test('discover settings resets the fields of a block the source left out', function (): void {
    fakeMailServerDiscovery(array_diff_key(discoveredMailSettings(), ['smtp_user' => true]));

    Livewire::test(MailAccounts::class)
        ->set('mailAccount.email', 'john@example.com')
        ->set('mailAccount.smtp_user', 'stale-user')
        ->call('discoverSettings')
        ->assertSet('mailAccount.smtp_host', 'smtp.example.com')
        ->assertSet('mailAccount.smtp_user', null);
});

test('mailer options leave out the array, failover, log and roundrobin mailers', function (): void {
    config(['mail.mailers' => [
        'smtp' => [],
        'log' => [],
        'array' => [],
        'failover' => [],
        'roundrobin' => [],
        'ses' => [],
    ]]);

    expect(MailSettingsForm::mailerOptions())->toBe(['smtp', 'ses']);
});

test('saves the tenant of a mail account', function (): void {
    $tenant = Tenant::factory()->create();

    Livewire::test(MailAccounts::class)
        ->set('mailAccount.name', 'Invoices')
        ->set('mailAccount.tenant_id', $tenant->getKey())
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect(MailAccount::query()->where('name', 'Invoices')->value('tenant_id'))->toBe($tenant->getKey());
});

test('hides the tenant select with a single active tenant', function (): void {
    Tenant::query()->whereKeyNot(Tenant::default()->getKey())->update(['is_active' => false]);
    Tenant::factory()->create(['is_active' => false]);

    Livewire::test(MailAccounts::class)
        ->assertDontSeeHtml('FluxErp%5CModels%5CTenant');
});

test('shows the tenant select with more than one active tenant', function (): void {
    Tenant::factory()->create(['is_active' => true]);

    Livewire::test(MailAccounts::class)
        ->assertSeeHtml('FluxErp%5CModels%5CTenant');
});

test('saves and clears the target folder after a purchase invoice', function (): void {
    $mailAccount = MailAccount::factory()->create();
    [$inbox, $done] = MailFolder::factory()->count(2)->for($mailAccount)->create();

    $component = Livewire::test(MailAccounts::class)
        ->call('editFolders', $mailAccount->getKey())
        ->call('editMailFolder', $inbox->getKey())
        ->assertSet('mailFolder.purchase_invoice_mail_folder_id', null)
        ->set('mailFolder.purchase_invoice_mail_folder_id', $done->getKey())
        ->call('saveMailFolder')
        ->assertHasNoErrors();

    expect($inbox->fresh()->purchase_invoice_mail_folder_id)->toBe($done->getKey());

    $component->call('editMailFolder', $inbox->getKey())
        ->assertSet('mailFolder.purchase_invoice_mail_folder_id', $done->getKey())
        ->set('mailFolder.purchase_invoice_mail_folder_id', null)
        ->call('saveMailFolder')
        ->assertHasNoErrors();

    expect($inbox->fresh()->purchase_invoice_mail_folder_id)->toBeNull();
});
