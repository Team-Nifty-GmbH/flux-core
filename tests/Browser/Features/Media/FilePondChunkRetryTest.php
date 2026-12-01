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

test('a chunk whose response got lost is resumed at the server offset', function (array $plan, array $expectedPatches): void {
    $page = visit('/contacts/contacts/' . $this->contact->getKey())
        ->assertNoSmoke();

    waitForElement($page, '[data-tab-name*="attachment"]');

    $page->script(<<<'JS'
        () => document.querySelector('[data-tab-name*="attachment"]').click()
    JS);

    waitForCondition($page, <<<'JS'
        () => document.querySelector('file-pond')?.noAttribution === true
    JS, 15000);

    $page->script(str_replace('PLAN', json_encode($plan), <<<'JS'
        async () => {
            const plan = PLAN;
            window.chunkPatches = [];
            const originalFetch = window.fetch;
            window.fetch = async (url, options) => {
                if (options?.method !== 'PATCH') {
                    return originalFetch(url, options);
                }

                const call = plan[window.chunkPatches.length + 1];

                if (call === 'offline') {
                    window.chunkPatches.push(0);

                    throw new TypeError('Failed to fetch');
                }

                const response = await originalFetch(url, options);
                window.chunkPatches.push(response.status);

                if (call === 'lost') {
                    throw new TypeError('Failed to fetch');
                }

                return response;
            };

            document.querySelector('file-pond').insertEntries([
                { src: new File([new Uint8Array(2.5 * 1024 * 1024)], 'foto.txt', { type: 'text/plain' }) },
            ]);
        }
    JS));

    waitForCondition($page, <<<'JS'
        () => ['STORE_COMPLETE', 'STORE_ERROR'].includes(
            document.querySelector('file-pond').currentEntries[0]?.extensionState.UploadStore?.status?.code
        )
    JS, 20000);

    $state = $page->script(<<<'JS'
        () => {
            const pond = document.querySelector('file-pond');
            const data = Alpine.$data(pond);

            return {
                status: pond.currentEntries[0].extensionState.UploadStore.status.code,
                patches: window.chunkPatches,
                temp: data.tempFilesId.length,
            };
        }
    JS);

    expect($state['status'])->toBe('STORE_COMPLETE')
        ->and($state['patches'])->toBe($expectedPatches)
        ->and($state['temp'])->toBe(1);
})->with([
    'first chunk' => [[1 => 'lost'], [200, 409, 200, 200]],
    'last chunk' => [[3 => 'lost'], [200, 200, 200, 404]],
    'offline after resync' => [[1 => 'lost', 3 => 'offline', 4 => 'offline'], [200, 409, 0, 0, 200, 200]],
]);
