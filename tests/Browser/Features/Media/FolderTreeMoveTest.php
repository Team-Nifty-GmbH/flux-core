<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');

    $this->contact = Contact::factory()->create();
    Address::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'is_main_address' => true,
    ]);

    foreach (['drafts.reports' => 'moved.pdf', 'archive.reports' => 'kept.pdf'] as $collection => $file) {
        $this->contact
            ->addMedia(UploadedFile::fake()->create($file))
            ->toMediaCollection($collection);
    }
});

test('a folder moved next to one with the same name shows up once with all files', function (): void {
    $page = visit('/contacts/contacts/' . $this->contact->getKey())
        ->assertNoSmoke();

    waitForElement($page, '[data-tab-name*="attachment"]');

    $page->script(<<<'JS'
        () => document.querySelector('[data-tab-name*="attachment"]').click()
    JS);

    $helpers = <<<'JS'
        const host = Array.from(document.querySelectorAll('[x-data]')).find((el) => {
            const data = window.Alpine?.$data(el);
            return data && typeof data.getNodePath === 'function' && data.tree?.length > 0;
        });
        const data = host ? Alpine.$data(host) : null;
        const flat = (nodes) => (nodes ?? []).flatMap((node) => [node, ...flat(node.children)]);
        const row = (slug) => Array.from(host.querySelectorAll('li[data-child-node]'))
            .find((el) => Alpine.$data(el).childNode?.slug === slug);
    JS;

    waitForCondition($page, "() => { {$helpers} return !! data; }", 15000);

    // Move the DOM node as the drag does, then run the handler the drop would run
    $page->script(<<<JS
        () => {
            {$helpers}
            const nodes = flat(data.tree);
            const archive = nodes.find((node) => node.slug === 'archive');
            data.openFolder(nodes.find((node) => node.slug === 'drafts'));
            data.openFolder(archive);
            const moved = row('drafts.reports');
            const target = row('archive.reports').parentElement;
            target.appendChild(moved);
            Alpine.\$data(host).\$wire.moveItem(
                JSON.parse(JSON.stringify(nodes.find((node) => node.slug === 'drafts.reports'))),
                JSON.parse(JSON.stringify(archive)),
                'drafts.reports',
                'archive',
            );
        }
    JS);

    waitForCondition($page, <<<JS
        () => {
            {$helpers}
            const reports = flat(data?.tree).filter((node) => node.slug === 'archive.reports');
            const rows = Array.from(host?.querySelectorAll('li[data-child-node]') ?? [])
                .filter((el) => Alpine.\$data(el).childNode?.name === 'Reports');

            return reports.length === 1
                && reports[0].children.length === 2
                && rows.length === 1
                && data.isOpen(flat(data.tree).find((node) => node.slug === 'archive'));
        }
    JS, 15000);

    expect($this->contact->media()->where('collection_name', 'archive.reports')->count())->toBe(2);
});
