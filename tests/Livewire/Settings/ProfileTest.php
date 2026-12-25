<?php

use FluxErp\Livewire\Settings\Profile;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Profile::class)
        ->assertOk();
});

test('every subscribable notification has a german label on the profile', function (): void {
    app()->setLocale('en');
    $englishLabels = Livewire::test(Profile::class)->get('notifications');

    app()->setLocale('de');
    $germanLabels = Livewire::test(Profile::class)->get('notifications');

    expect($germanLabels)->not->toBeEmpty();

    foreach ($germanLabels as $notificationClass => $germanLabel) {
        expect($germanLabel)
            ->not->toBe(data_get($englishLabels, $notificationClass), $notificationClass . ' has no german label');
    }
});

test('the pop up toggle starts at the instance default and saves the choice of the user', function (): void {
    FluxErp\Settings\CoreSettings::fake(['notification_popups' => false]);
    $this->user->update(['notification_popups' => null]);

    Livewire::actingAs($this->user)
        ->test(Profile::class)
        ->assertSet('user.notification_popups', false)
        ->set('user.notification_popups', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->user->refresh()->notification_popups)->toBeTrue();
});

test('a push error from the browser is shown in the language of the user', function (): void {
    app()->setLocale('de');

    Livewire::test(Profile::class)
        ->dispatch('push-error', message: 'Notification permission was not granted')
        ->assertToastNotification(title: 'Benachrichtigungen wurden nicht erlaubt', type: 'error');
});
