<?php

use FluxErp\Livewire\Settings\Tenants;
use FluxErp\Models\Tenant;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Tenants::class)
        ->assertOk();
});

test('edit with null resets form and opens modal', function (): void {
    Livewire::test(Tenants::class)
        ->call('edit', null)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('tenant.id', null)
        ->assertSet('tenant.name', null)
        ->assertSet('tenant.ceo', null)
        ->assertSet('tenant.city', null)
        ->assertOpensModal('edit-tenant');
});

test('edit with model fills form and opens modal', function (): void {
    $tenant = Tenant::factory()->create();

    Livewire::test(Tenants::class)
        ->call('edit', $tenant->getKey())
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('tenant.id', $tenant->getKey())
        ->assertSet('tenant.name', $tenant->name)
        ->assertOpensModal('edit-tenant');
});

test('download with null media shows an error toast instead of crashing', function (): void {
    Livewire::actingAs($this->user)
        ->test(Tenants::class)
        ->call('download', null)
        ->assertOk()
        ->assertHasNoErrors();
});

test('saves the mail theme of a tenant', function (): void {
    $tenant = Tenant::factory()->create();

    Livewire::test(Tenants::class)
        ->call('edit', $tenant->getKey())
        ->set('tenant.mail_theme.primary_color', '#112233')
        ->set('tenant.mail_theme.heading_font', 'Georgia, serif')
        ->set('tenant.mail_theme.footer_text', 'Example Street 1')
        ->call('save')
        ->assertReturned(true)
        ->assertHasNoErrors();

    expect($tenant->refresh()->mail_theme)
        ->toMatchArray([
            'primary_color' => '#112233',
            'heading_font' => 'Georgia, serif',
            'footer_text' => 'Example Street 1',
        ]);
});

test('rejects a mail theme value that could break out of the stylesheet', function (string $key, string $value): void {
    $tenant = Tenant::factory()->create();

    Livewire::test(Tenants::class)
        ->call('edit', $tenant->getKey())
        ->set('tenant.mail_theme.' . $key, $value)
        ->call('save')
        ->assertReturned(false)
        ->assertHasErrors('tenant.mail_theme.' . $key);

    expect($tenant->refresh()->mail_theme)->toBeNull();
})->with([
    ['primary_color', 'red; } body { display: none'],
    ['body_font', 'Arial; } body { display: none'],
]);
