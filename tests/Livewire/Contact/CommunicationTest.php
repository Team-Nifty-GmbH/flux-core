<?php

use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Livewire\Contact\Communication;
use FluxErp\Models\Communication as CommunicationModel;
use FluxErp\Models\Contact;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Communication::class)
        ->assertOk();
});

test('edit without arguments resets form and opens modal', function (): void {
    Livewire::test(Communication::class)
        ->call('edit')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('communication.id', null)
        ->assertSet('communication.subject', null)
        ->assertSet('communication.to', [])
        ->assertSet('communication.cc', [])
        ->assertSet('communication.bcc', [])
        ->assertOpensModal('edit-communication');
});

test('edit with null resets form and opens modal', function (): void {
    Livewire::test(Communication::class)
        ->call('edit', null)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('communication.id', null)
        ->assertSet('communication.subject', null)
        ->assertOpensModal('edit-communication');
});

test('saving keeps staged attachments and removes deleted ones', function (): void {
    $contact = Contact::factory()->create();
    $communication = CommunicationModel::factory()->create([
        'communication_type_enum' => CommunicationTypeEnum::Mail,
    ]);
    $old = $communication->addMedia(UploadedFile::fake()->create('old.pdf', 10, 'application/pdf'))
        ->toMediaCollection('attachments');

    Livewire::test(Communication::class, ['modelId' => $contact->getKey()])
        ->call('edit', $communication->getKey())
        ->assertSet('attachments.stagedFiles.0.id', $old->getKey())
        ->set('attachments.stagedFiles.0.shouldDelete', true)
        ->set('attachments.file', [
            UploadedFile::fake()->create('first.pdf', 10, 'application/pdf'),
            UploadedFile::fake()->create('second.pdf', 10, 'application/pdf'),
        ])
        ->call('save')
        ->assertReturned(true)
        ->assertHasNoErrors();

    expect($communication->refresh()->getMedia('attachments')->pluck('file_name')->sort()->values()->all())
        ->toBe(['first.pdf', 'second.pdf'])
        ->and($old->fresh())->toBeNull();
});

test('saving removes several deleted attachments at once', function (): void {
    $contact = Contact::factory()->create();
    $communication = CommunicationModel::factory()->create([
        'communication_type_enum' => CommunicationTypeEnum::Mail,
    ]);
    $first = $communication->addMedia(UploadedFile::fake()->create('first.pdf', 10, 'application/pdf'))
        ->toMediaCollection('attachments');
    $second = $communication->addMedia(UploadedFile::fake()->create('second.pdf', 10, 'application/pdf'))
        ->toMediaCollection('attachments');

    Livewire::test(Communication::class, ['modelId' => $contact->getKey()])
        ->call('edit', $communication->getKey())
        ->set('attachments.stagedFiles.0.shouldDelete', true)
        ->set('attachments.stagedFiles.1.shouldDelete', true)
        ->call('save')
        ->assertReturned(true)
        ->assertHasNoErrors();

    expect($first->fresh())->toBeNull()
        ->and($second->fresh())->toBeNull();
});
