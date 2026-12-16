<?php

use FluxErp\Livewire\Ticket\Ticket as TicketView;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Ticket;
use FluxErp\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->ticket = Ticket::factory()->create([
        'authenticatable_type' => morph_alias(User::class),
        'authenticatable_id' => $this->user->id,
    ]);
});

test('renders successfully', function (): void {
    Livewire::test(TicketView::class, ['id' => $this->ticket->id])
        ->assertOk();
});

test('switch tabs', function (): void {
    Livewire::test(TicketView::class, ['id' => $this->ticket->id])->cycleTabs();
});

test('choosing an author saves it without saving the rest of the form', function (): void {
    $address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
    ]);
    $title = $this->ticket->title;

    Livewire::test(TicketView::class, ['id' => $this->ticket->getKey()])
        ->set('ticket.title', 'Unsaved title')
        ->set('authorTypeContact', true)
        ->set('ticket.authenticatable_id', $address->getKey())
        ->assertHasNoErrors()
        ->assertSet('ticket.authenticatable.name', $address->getLabel())
        ->call('fetchTicket')
        ->assertSet('authorTypeContact', true)
        ->assertSet('ticket.authenticatable_id', $address->getKey());

    $this->ticket->refresh();

    expect($this->ticket->authenticatable_type)->toBe(morph_alias(Address::class))
        ->and($this->ticket->authenticatable_id)->toBe($address->getKey())
        ->and($this->ticket->title)->toBe($title);
});
