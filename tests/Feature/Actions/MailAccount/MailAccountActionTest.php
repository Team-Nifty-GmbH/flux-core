<?php

use FluxErp\Actions\MailAccount\CreateMailAccount;
use FluxErp\Actions\MailAccount\DeleteMailAccount;
use FluxErp\Actions\MailAccount\UpdateMailAccount;
use FluxErp\Models\MailAccount;
use FluxErp\Models\Tenant;

test('create mail account', function (): void {
    $account = CreateMailAccount::make(['name' => 'Support Inbox'])
        ->validate()->execute();

    expect($account)->toBeInstanceOf(MailAccount::class)
        ->name->toBe('Support Inbox');
});

test('create mail account requires name', function (): void {
    CreateMailAccount::assertValidationErrors([], 'name');
});

test('update mail account', function (): void {
    $account = MailAccount::factory()->create();

    $updated = UpdateMailAccount::make([
        'id' => $account->getKey(),
        'name' => 'Sales Inbox',
    ])->validate()->execute();

    expect($updated->name)->toBe('Sales Inbox');
});

test('delete mail account', function (): void {
    $account = MailAccount::factory()->create();

    expect(DeleteMailAccount::make(['id' => $account->getKey()])
        ->validate()->execute())->toBeTrue();
});

test('mail account stores a tenant', function (): void {
    $tenant = Tenant::factory()->create();

    $account = CreateMailAccount::make(['name' => 'Invoices', 'tenant_id' => $tenant->getKey()])
        ->validate()->execute();

    expect($account->tenant->getKey())->toBe($tenant->getKey());

    $updated = UpdateMailAccount::make(['id' => $account->getKey(), 'tenant_id' => null])
        ->validate()->execute();

    expect($updated->tenant_id)->toBeNull();
});

test('mail account rejects an unknown tenant', function (): void {
    CreateMailAccount::assertValidationErrors(['name' => 'Invoices', 'tenant_id' => 999999], 'tenant_id');
});
