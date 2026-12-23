<?php

use FluxErp\Livewire\Widgets\Favorites;
use FluxErp\Models\User;
use Livewire\Livewire;

test('renders a hint without favorites', function (): void {
    Livewire::actingAs($this->user)
        ->test(Favorites::class)
        ->assertOk()
        ->assertSee(__('No favorites yet. Add pages under Favorites in the menu.'));
});

test('shows only the favorites of the authenticated user', function (): void {
    $this->user->favorites()->create([
        'name' => 'My open orders',
        'url' => '/orders/list?own=1',
    ]);

    User::factory()
        ->create(['language_id' => $this->user->language_id])
        ->favorites()
        ->create([
            'name' => 'Foreign favorite',
            'url' => '/contacts?foreign=1',
        ]);

    Livewire::actingAs($this->user)
        ->test(Favorites::class)
        ->assertSee('My open orders')
        ->assertSeeHtml('href="/orders/list?own=1"')
        ->assertDontSee('Foreign favorite')
        ->assertDontSeeHtml('/contacts?foreign=1')
        ->assertDontSee(__('No favorites yet. Add pages under Favorites in the menu.'));
});
