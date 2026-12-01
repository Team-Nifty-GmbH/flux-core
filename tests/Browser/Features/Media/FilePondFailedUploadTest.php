<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    $this->defaultLanguage->update(['language_code' => 'de']);

    // every upload runs into a 429, like the 61st file within a minute under throttle:60,1
    app()->bind('upload-always-throttled', fn () => new class()
    {
        public function handle(Request $request, Closure $next): never
        {
            abort(429);
        }
    });
    config(['livewire.temporary_file_upload.middleware' => 'upload-always-throttled']);

    $this->contact = Contact::factory()->create();
    Address::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'is_main_address' => true,
    ]);
    $this->contact
        ->addMedia(UploadedFile::fake()->create('alt.txt'))
        ->toMediaCollection('Vertraege');
});

test('a file rejected with 429 stays in the pond with its reason and does not block saving', function (): void {
    $page = visit('/contacts/contacts/' . $this->contact->getKey())
        ->assertNoSmoke();

    waitForElement($page, '[data-tab-name*="attachment"]');

    $page->script(<<<'JS'
        () => document.querySelector('[data-tab-name*="attachment"]').click()
    JS);

    waitForCondition($page, <<<'JS'
        () => document.querySelector('file-pond')?.noAttribution === true
            && [...document.querySelectorAll('div.truncate')].some((node) => node.textContent.trim() === 'Vertraege')
    JS, 15000);

    $page->script(<<<'JS'
        () => [...document.querySelectorAll('div.truncate')]
            .find((node) => node.textContent.trim() === 'Vertraege')
            .click()
    JS);

    waitForCondition($page, <<<'JS'
        () => document.querySelector('file-pond').checkVisibility()
    JS, 15000);

    $page->script(<<<'JS'
        () => document.querySelector('file-pond').insertEntries([
            { src: new File(['content'], 'vertrag.txt', { type: 'text/plain' }) },
        ])
    JS);

    waitForCondition($page, <<<'JS'
        () => {
            const pond = document.querySelector('file-pond');
            const data = Alpine.$data(pond);

            return pond.currentEntries.length === 0
                || (pond.currentEntries[0].extensionState.UploadStore?.status?.code === 'STORE_ERROR'
                    && data.isLoadingFiles.length === 0);
        }
    JS, 15000);

    waitForCondition($page, <<<'JS'
        () => {
            const text = (root) => [...root.querySelectorAll('*')]
                .map((node) => (node.shadowRoot ? text(node.shadowRoot) : node.textContent))
                .join(' ');

            return text(document.querySelector('file-pond').shadowRoot)
                .includes('Zu viele Dateien gleichzeitig, bitte erneut versuchen');
        }
    JS, 15000);

    $state = $page->script(<<<'JS'
        () => {
            const pond = document.querySelector('file-pond');
            const data = Alpine.$data(pond);

            return {
                files: pond.currentEntries.map((entry) => entry.file?.name),
                loading: data.isLoadingFiles.length,
                temp: data.tempFilesId.length,
            };
        }
    JS);

    expect($state['files'])->toBe(['vertrag.txt'])
        ->and($state['loading'])->toBe(0)
        ->and($state['temp'])->toBe(0);
});
