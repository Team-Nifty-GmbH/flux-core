<?php

use FluxErp\Livewire\Dashboard\Dashboard;

test('the chosen time frame survives a reload and a new login', function (): void {
    $wire = "Livewire.all().find(component => component.name === 'dashboard.dashboard').\$wire";
    $timeFrame = $wire . '.params.timeFrame';

    $page = visit('/')
        ->assertNoSmoke()
        ->assertRoute('dashboard')
        ->assertScript($timeFrame, 'This Month')
        ->click('This Month')
        ->click('This Year')
        ->assertScript($timeFrame, 'This Year')
        ->assertScript($wire . '.wireModel()', 'params');

    expect(
        $this->user
            ->getCalendarSettings(Dashboard::class)
            ->value('settings')
    )
        ->toHaveKey('timeFrame', 'This Year');

    $page->navigate('/')
        ->assertRoute('dashboard')
        ->assertScript($timeFrame, 'This Year')
        ->assertSee('This Year');

    $this->actingAsGuest();

    visit('/')
        ->assertRoute('login')
        ->type('password', 'password')
        ->type('email', $this->user->email)
        ->click('Login')
        ->assertRoute('dashboard')
        ->assertScript($timeFrame, 'This Year')
        ->assertSee('This Year');
});
