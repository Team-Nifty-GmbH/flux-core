<?php

use FluxErp\Livewire\Address\Comments;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use Livewire\Livewire;

beforeEach(function (): void {
    $contact = Contact::factory()->create();

    $this->address = Address::factory()->create([
        'contact_id' => $contact->id,
    ]);
});

test('renders successfully', function (): void {
    Livewire::test(Comments::class, ['modelId' => $this->address->id])
        ->assertOk();
});

test('a freshly saved comment can be edited by its author right away', function (): void {
    Livewire::test(Comments::class, ['modelId' => $this->address->id])
        ->call('saveComment', ['comment' => 'Fresh'])
        ->assertReturned(fn (?array $comment): bool => data_get($comment, 'is_current_user') === true)
        ->assertHasNoErrors();
});
