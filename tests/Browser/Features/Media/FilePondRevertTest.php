<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');

    $this->contact = Contact::factory()->create();
    Address::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'is_main_address' => true,
    ]);
});

test('reverting an uploaded file drops it from the files to submit', function (): void {
    $page = visit('/contacts/contacts/' . $this->contact->getKey())
        ->assertNoSmoke();

    waitForElement($page, '[data-tab-name*="attachment"]');

    $page->script(<<<'JS'
        () => document.querySelector('[data-tab-name*="attachment"]').click()
    JS);

    waitForCondition($page, <<<'JS'
        () => document.querySelector('file-pond')?.noAttribution === true
    JS, 15000);

    $page->script(<<<'JS'
        () => document.querySelector('file-pond').insertEntries([
            { src: new File([new Uint8Array(1.5 * 1024 * 1024)], 'vertrag.txt', { type: 'text/plain' }) },
        ])
    JS);

    waitForCondition($page, <<<'JS'
        () => document.querySelector('file-pond').currentEntries[0]?.extensionState.UploadStore?.status?.code === 'STORE_COMPLETE'
    JS, 20000);

    $uploaded = $page->script(<<<'JS'
        () => Alpine.$data(document.querySelector('file-pond')).tempFilesId.length
    JS);

    $page->script(<<<'JS'
        () => {
            const pond = document.querySelector('file-pond');

            pond.updateEntry(pond.currentEntries[0].id, { state: { store: false } });
        }
    JS);

    waitForCondition($page, <<<'JS'
        () => document.querySelector('file-pond').currentEntries.length === 0
    JS, 15000);

    $reverted = $page->script(<<<'JS'
        () => Alpine.$data(document.querySelector('file-pond')).tempFilesId.length
    JS);

    expect($uploaded)->toBe(1)
        ->and($reverted)->toBe(0);
});
