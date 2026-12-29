<?php

use FluxErp\Actions\Record\MergeRecords;
use FluxErp\Livewire\RecordMerging;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Employee;
use FluxErp\Models\NotificationSetting;
use FluxErp\Models\Permission;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(RecordMerging::class)
        ->assertOk();
});

test('dispatches record merging from trait without backslash issues', function (): void {
    $contacts = Contact::factory()->count(2)->create();

    Livewire::test(RecordMerging::class)
        ->dispatch('show-record-merging', recordIds: $contacts->pluck('id')->toArray(), modelClass: Contact::class)
        ->assertOk()
        ->assertSet('mergeRecords.model_type', morph_alias(Contact::class));
});

test('handles malformed model class gracefully', function (): void {
    Livewire::test(RecordMerging::class)
        ->dispatch('show-record-merging', recordIds: [1, 2], modelClass: 'FluxErpModelsContact')
        ->assertOk();
});

test('shows the user why a merge failed instead of reporting success', function (): void {
    $contact = Contact::factory()->create();
    [$main, $merge] = Address::factory()
        ->count(2)
        ->create([
            'contact_id' => $contact->getKey(),
            'language_id' => $this->defaultLanguage->getKey(),
            'is_main_address' => false,
        ])
        ->all();

    foreach ([$main, $merge] as $address) {
        NotificationSetting::query()->create([
            'notifiable_type' => $address->getMorphClass(),
            'notifiable_id' => $address->getKey(),
            'notification_type' => 'conflict',
            'channel' => 'mail',
        ]);
    }

    Livewire::test(RecordMerging::class)
        ->dispatch('show-record-merging', recordIds: [$main->getKey(), $merge->getKey()], modelClass: Address::class)
        ->call('toggleRecord', $main->getKey())
        ->call('merge')
        ->assertReturned(false)
        ->assertHasErrors('notificationSettings');

    expect(Address::query()->whereKey($merge->getKey())->exists())->toBeTrue();
});

test('does not load records without the merge permission', function (): void {
    $contacts = Contact::factory()->count(2)->create();
    Permission::findOrCreate('action.' . MergeRecords::name(), 'web');

    Livewire::test(RecordMerging::class)
        ->dispatch('show-record-merging', recordIds: $contacts->pluck('id')->toArray(), modelClass: Contact::class)
        ->assertOk()
        ->assertSet('records', [])
        ->assertToastNotification(type: 'error');
});

test('rejects a class that is not a model', function (): void {
    Livewire::test(RecordMerging::class)
        ->dispatch('show-record-merging', recordIds: [1, 2], modelClass: MergeRecords::class)
        ->assertOk()
        ->assertSet('records', [])
        ->assertToastNotification(type: 'error');
});

test('leaves encrypted attributes out of the loaded records', function (): void {
    $employees = collect(['First', 'Second'])
        ->map(fn (string $firstname) => Employee::query()->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'firstname' => $firstname,
            'lastname' => 'Employee',
            'iban' => 'DE02120300000000202051',
            'is_active' => true,
        ]));

    $component = Livewire::test(RecordMerging::class)
        ->dispatch('show-record-merging', recordIds: $employees->pluck('id')->toArray(), modelClass: Employee::class)
        ->assertOk()
        ->assertCount('records', 2);

    expect($component->get('records.0'))->not->toHaveKey('iban')
        ->and(array_column($component->get('columns'), 'name'))->not->toContain('iban', 'password')
        ->and(json_encode($component->snapshot))->not->toContain('DE02120300000000202051');
});
