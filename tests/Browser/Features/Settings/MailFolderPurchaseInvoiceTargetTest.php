<?php

use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;

test('the target folder after a purchase invoice offers only other folders of the same account', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $inbox = MailFolder::factory()->for($mailAccount)->create(['name' => 'Posteingang', 'slug' => 'INBOX']);
    $done = MailFolder::factory()->for($mailAccount)->create(['name' => 'Erledigt', 'slug' => 'Erledigt']);
    MailFolder::factory()->for(MailAccount::factory())->create(['name' => 'Fremder Ordner', 'slug' => 'Fremd']);

    $page = visit(route('settings.mail-accounts'))->assertNoSmoke();

    $page->script(
        "() => Livewire.getByName('settings.mail-accounts')[0].editFolders({$mailAccount->getKey()})"
    );
    $page->assertSee('Posteingang')
        ->click('#mail-folders >> text=Posteingang');

    waitForCondition(
        $page,
        "() => Livewire.getByName('settings.mail-accounts')[0].mailFolder.id === {$inbox->getKey()}",
        10000
    );

    $select = '#mail-folder-purchase-invoice-mail-folder-id';
    $page->click($select . ' [dusk="tallstackui_select_open_close"]');

    $visibleOptions = "[...document.querySelectorAll('[role=\"option\"]')].filter((option) => option.offsetParent)";
    waitForCondition($page, "() => {$visibleOptions}.length > 0", 10000);

    $options = $page->script("() => {$visibleOptions}.map((option) => option.textContent.trim())");

    expect($options)->toHaveCount(1)
        ->and($options[0])->toContain('Erledigt');

    $page->script("() => {$visibleOptions}[0].click()");
    waitForCondition(
        $page,
        "() => Livewire.getByName('settings.mail-accounts')[0].mailFolder.purchase_invoice_mail_folder_id === {$done->getKey()}",
        10000
    );
    $page->script("async () => await Livewire.getByName('settings.mail-accounts')[0].saveMailFolder()");

    expect($inbox->fresh()->purchase_invoice_mail_folder_id)->toBe($done->getKey());

    $page->click('#mail-folders >> text=Erledigt');

    waitForCondition(
        $page,
        "() => Livewire.getByName('settings.mail-accounts')[0].mailFolder.id === {$done->getKey()}
            && ! document.querySelector('{$select}').textContent.includes('Erledigt')",
        10000
    );

    $page->click('#mail-folders >> text=Posteingang');

    waitForCondition(
        $page,
        "() => document.querySelector('{$select}').textContent.includes('Erledigt')",
        10000
    );
    $page->assertNoJavascriptErrors();
});
