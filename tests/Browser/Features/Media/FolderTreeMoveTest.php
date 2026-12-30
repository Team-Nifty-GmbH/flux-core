<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\MediaFolder;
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

test('a file moved between folders below a top level folder shows up once in its new folder', function (): void {
    $contracts = MediaFolder::create(['name' => 'Contracts']);
    $this->contact->mediaFolders()->attach($contracts->getKey());
    $old = MediaFolder::create(['name' => 'Old', 'parent_id' => $contracts->getKey()]);
    $media = $contracts
        ->addMedia(UploadedFile::fake()->create('signed.pdf'))
        ->toMediaCollection('files');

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
        const rows = () => Array.from(host?.querySelectorAll('li[data-child-node]') ?? [])
            .filter((el) => Alpine.$data(el).childNode?.file_name === 'signed.pdf');
    JS;

    waitForCondition($page, "() => { {$helpers} return rows().length === 1; }", 15000);

    $page->script(<<<JS
        () => {
            {$helpers}
            const nodes = flat(data.tree);
            data.\$wire.moveItem(
                JSON.parse(JSON.stringify(nodes.find((node) => node.id === {$media->getKey()}))),
                JSON.parse(JSON.stringify(nodes.find((node) => node.id === {$old->getKey()}))),
                null,
                null,
            );
        }
    JS);

    waitForCondition($page, <<<JS
        () => {
            {$helpers}
            const moved = flat(data?.tree).filter((node) => node.file_name === 'signed.pdf');
            const shown = rows();

            return moved.length === 1
                && shown.length === 1
                && Alpine.\$data(shown[0]).childNode.id === moved[0].id
                && Alpine.\$data(shown[0].parentElement.closest('li[data-child-node]')).childNode.id
                    === {$old->getKey()};
        }
    JS, 15000);

    expect($old->media()->where('file_name', 'signed.pdf')->count())->toBe(1)
        ->and($contracts->media()->count())->toBe(0);
});
