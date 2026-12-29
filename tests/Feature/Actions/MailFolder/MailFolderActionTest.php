<?php

use FluxErp\Actions\MailFolder\CreateMailFolder;
use FluxErp\Actions\MailFolder\DeleteMailFolder;
use FluxErp\Actions\MailFolder\UpdateMailFolder;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;

beforeEach(function (): void {
    $this->mailAccount = MailAccount::factory()->create();
});

test('create mail folder', function (): void {
    $folder = CreateMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'Inbox',
        'slug' => 'inbox',
    ])->validate()->execute();

    expect($folder)->name->toBe('Inbox');
});

test('create mail folder requires mail_account_id name slug', function (): void {
    CreateMailFolder::assertValidationErrors([], ['mail_account_id', 'name', 'slug']);
});

test('update mail folder', function (): void {
    $folder = CreateMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'Original',
        'slug' => 'original',
    ])->validate()->execute();

    $updated = UpdateMailFolder::make([
        'id' => $folder->getKey(),
        'name' => 'Archive',
    ])->validate()->execute();

    expect($updated->name)->toBe('Archive');
});

test('delete mail folder', function (): void {
    $folder = CreateMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'Temp',
        'slug' => 'temp',
    ])->validate()->execute();

    expect(DeleteMailFolder::make(['id' => $folder->getKey()])
        ->validate()->execute())->toBeTrue();
});

test('a mail account has at most one sent folder', function (): void {
    $otherAccount = MailAccount::factory()->create();
    [$sent, $outbox] = collect(['Sent', 'Postausgang'])->map(fn (string $name) => CreateMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => $name,
        'slug' => $name,
        'is_sent' => $name === 'Sent',
    ])->validate()->execute());
    $otherSent = CreateMailFolder::make([
        'mail_account_id' => $otherAccount->getKey(),
        'name' => 'Sent',
        'slug' => 'Sent',
        'is_sent' => true,
    ])->validate()->execute();

    UpdateMailFolder::make(['id' => $outbox->getKey(), 'is_sent' => true])->validate()->execute();

    expect($outbox->refresh()->is_sent)->toBeTrue()
        ->and($sent->refresh()->is_sent)->toBeFalse()
        ->and($otherSent->refresh()->is_sent)->toBeTrue();
});

test('a mail account has at most one trash and one junk folder', function (string $flag): void {
    $otherAccount = MailAccount::factory()->create();
    [$first, $second] = collect(['Trash', 'Papierkorb'])->map(fn (string $name) => CreateMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => $name,
        'slug' => $name,
        $flag => $name === 'Trash',
    ])->validate()->execute());
    $other = CreateMailFolder::make([
        'mail_account_id' => $otherAccount->getKey(),
        'name' => 'Trash',
        'slug' => 'Trash',
        $flag => true,
    ])->validate()->execute();

    UpdateMailFolder::make(['id' => $second->getKey(), $flag => true])->validate()->execute();

    expect($second->refresh()->{$flag})->toBeTrue()
        ->and($first->refresh()->{$flag})->toBeFalse()
        ->and($other->refresh()->{$flag})->toBeTrue();
})->with(['is_trash', 'is_junk']);

test('takes a folder of the same mail account as target after a purchase invoice', function (): void {
    [$inbox, $done] = MailFolder::factory()->count(2)->for($this->mailAccount)->create();

    $updated = UpdateMailFolder::make([
        'id' => $inbox->getKey(),
        'purchase_invoice_mail_folder_id' => $done->getKey(),
    ])
        ->validate()
        ->execute();

    expect($updated->purchaseInvoiceMailFolder->is($done))->toBeTrue();

    DeleteMailFolder::make(['id' => $done->getKey()])->validate()->execute();

    expect($inbox->fresh())->not->toBeNull()
        ->purchase_invoice_mail_folder_id->toBeNull();
});

test('refuses the folder itself or a folder of another mail account as target after a purchase invoice', function (): void {
    $inbox = MailFolder::factory()->for($this->mailAccount)->create();
    $foreign = MailFolder::factory()->for(MailAccount::factory())->create();

    foreach ([$inbox, $foreign] as $target) {
        UpdateMailFolder::assertValidationErrors(
            ['id' => $inbox->getKey(), 'purchase_invoice_mail_folder_id' => $target->getKey()],
            'purchase_invoice_mail_folder_id'
        );
    }

    CreateMailFolder::assertValidationErrors(
        [
            'mail_account_id' => $this->mailAccount->getKey(),
            'purchase_invoice_mail_folder_id' => $foreign->getKey(),
            'name' => 'Invoices',
            'slug' => 'Invoices',
        ],
        'purchase_invoice_mail_folder_id'
    );

    expect($inbox->fresh()->purchase_invoice_mail_folder_id)->toBeNull();
});
