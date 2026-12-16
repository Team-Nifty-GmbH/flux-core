<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Ticket;
use FluxErp\Models\User;

test('author select follows the reloaded author after a comment is saved without choosing one', function (): void {
    $ticket = Ticket::factory()->create([
        'authenticatable_type' => morph_alias(User::class),
        'authenticatable_id' => $this->user->getKey(),
    ]);

    $page = visit(route('tickets.id', ['id' => $ticket->getKey()]))
        ->assertNoSmoke();

    $page->script(<<<'JS'
        () => document.querySelector('[wire\\:model\\.live="authorTypeContact"]').click()
    JS);
    $page->wait(1);

    $page->script(<<<'JS'
        () => Livewire.all()
            .find((component) => component.name === 'ticket.comments')
            .$wire.saveComment({ comment: 'Author check' })
    JS);
    $page->wait(2);

    $state = $page->script(<<<'JS'
        () => {
            const select = document.getElementById('author-select');

            return {
                url: Alpine.$data(select.querySelector('[x-data]')).request.url,
                label: select.innerText,
            };
        }
    JS);

    expect($state['url'])->toEndWith('/search/' . morph_alias(User::class))
        ->and($state['label'])->toContain($this->user->name);
});

test('chosen author is saved and still shown after a comment is saved', function (): void {
    $ticket = Ticket::factory()->create([
        'authenticatable_type' => morph_alias(User::class),
        'authenticatable_id' => $this->user->getKey(),
    ]);
    $address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
    ]);

    $page = visit(route('tickets.id', ['id' => $ticket->getKey()]))
        ->assertNoSmoke();

    $page->script(<<<'JS'
        () => document.querySelector('[wire\\:model\\.live="authorTypeContact"]').click()
    JS);
    $page->wait(1);

    $page->click($this->tsSelect('ticket.authenticatable_id'))
        ->assertSee($address->name)
        ->click($this->tsSelectOption($address->name));

    $page->script(<<<'JS'
        () => Livewire.all()
            .find((component) => component.name === 'ticket.comments')
            .$wire.saveComment({ comment: 'Author check' })
    JS);
    $page->wait(2);

    $state = $page->script(<<<'JS'
        () => {
            const select = document.getElementById('author-select');

            return {
                url: Alpine.$data(select.querySelector('[x-data]')).request.url,
                label: select.innerText,
            };
        }
    JS);

    expect($ticket->refresh()->authenticatable_type)->toBe(morph_alias(Address::class))
        ->and($ticket->authenticatable_id)->toBe($address->getKey())
        ->and($state['url'])->toEndWith('/search/' . morph_alias(Address::class))
        ->and($state['label'])->toContain($address->name);
});
