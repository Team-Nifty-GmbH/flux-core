<?php

test('german translation exists', function (string $key): void {
    $translations = json_decode(file_get_contents(__DIR__ . '/../../lang/de.json'), true);

    expect($translations)->toHaveKey($key)
        ->and(data_get($translations, [$key]))->not->toBe($key);
})->with([
    'Send payment reminders|The payment reminders for the selected invoices are sent now. This cannot be undone.|Cancel|Send',
    'Send payment reminders|The payment reminders for this group are sent now. This cannot be undone.|Cancel|Send',
    'Book depreciations|All depreciations due until today are booked. Continue?|Cancel|Book',
    'Revoke absence request|The absence request is revoked. Continue?|Cancel|Revoke',
    'Disable',
    'Two-factor authentication is required by your administrator.',
    'Your administrator requires you to enable two-factor authentication.',
    'Test notification sent! Check your mobile device.',
    'Email sent successfully!',
    'Connection failed',
    'Record not found',
    'No virtual bank connection found',
    'Template rendering failed: ',
    'Login Link',
    'New Work Time Model',
    'Week :number',
    'Direct',
    'Exit',
    'No vacation data available',
    'Bar',
    'Line',
    'Area',
    'Won Leads',
    'Lost Leads',
    'Team Absence Calendar',
    'The selected :attribute must belong to the loan tenant.',
    'Web Push requires HTTPS connection (or localhost)',
    'Service Workers are not supported in this browser',
    'Push notifications are not supported in this browser',
    'Notifications are not supported in this browser',
    'Failed to register Service Worker. Please check your browser settings.',
    'Notification permission was denied. Please enable notifications in your browser settings.',
    'Notification permission was not granted',
    'Failed to subscribe to push notifications. Please try again.',
    'Fully assigned',
    'Partially assigned',
    'Not assigned',
    'Differs from the invoice total',
]);

test('duration columns are not labelled as milliseconds', function (): void {
    $translations = json_decode(file_get_contents(__DIR__ . '/../../lang/de.json'), true);

    expect(data_get($translations, ['Total Time Ms']))->toBe('Gesamtzeit')
        ->and(data_get($translations, ['Paused Time Ms']))->toBe('Pausenzeit');
});
