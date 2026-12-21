<?php

use FluxErp\Livewire\Contact\Accounting\SepaMandates;
use FluxErp\Models\Contact;
use FluxErp\Models\SepaMandate;
use FluxErp\Models\Tenant;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(SepaMandates::class)
        ->assertOk();
});

test('edit with null resets form and opens modal', function (): void {
    Livewire::test(SepaMandates::class)
        ->call('edit', null)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('sepaMandate.id', null)
        ->assertSet('sepaMandate.contact_bank_connection_id', null)
        ->assertOpensModal('edit-sepa-mandate-modal');
});

test('save stores the entered mandate reference number', function (): void {
    $contact = Contact::factory()->create();

    $component = new class() extends SepaMandates
    {
        public function mount(?int $contactId = null): void
        {
            parent::mount();

            $this->contact->id = $contactId;
        }
    };

    Livewire::test($component, ['contactId' => $contact->getKey()])
        ->call('edit', null)
        ->set('sepaMandate.sepa_mandate_type_enum', 'BASIC')
        ->set('sepaMandate.mandate_reference_number', 'MANDATE-2019-0815')
        ->call('save')
        ->assertReturned(true)
        ->assertHasNoErrors();

    expect(SepaMandate::query()->where('contact_id', $contact->getKey())->value('mandate_reference_number'))
        ->toBe('MANDATE-2019-0815');
});

test('save stores the mandate for the selected tenant', function (): void {
    $contact = Contact::factory()->create();
    $otherTenant = Tenant::factory()->create(['is_default' => false]);

    $component = new class() extends SepaMandates
    {
        public function mount(?int $contactId = null): void
        {
            parent::mount();

            $this->contact->id = $contactId;
        }
    };

    Livewire::test($component, ['contactId' => $contact->getKey()])
        ->call('edit', null)
        ->assertSet('sepaMandate.tenant_id', Tenant::default()->getKey())
        ->set('sepaMandate.tenant_id', $otherTenant->getKey())
        ->set('sepaMandate.sepa_mandate_type_enum', 'BASIC')
        ->call('save')
        ->assertReturned(true)
        ->assertHasNoErrors();

    expect(SepaMandate::query()->where('contact_id', $contact->getKey())->value('tenant_id'))
        ->toBe($otherTenant->getKey());
});

test('save rejects a tenant the contact is not assigned to', function (): void {
    $tenant = Tenant::default();
    $otherTenant = Tenant::factory()->create(['is_default' => false]);
    $contact = Contact::factory()->create();
    $contact->tenants()->sync([$tenant->getKey()]);

    $component = new class() extends SepaMandates
    {
        public function mount(?int $contactId = null, array $tenants = []): void
        {
            parent::mount();

            $this->contact->id = $contactId;
            $this->contact->tenants = $tenants;
        }
    };

    Livewire::test($component, ['contactId' => $contact->getKey(), 'tenants' => [$tenant->getKey()]])
        ->call('edit', null)
        ->assertSet('sepaMandate.tenant_id', $tenant->getKey())
        ->set('sepaMandate.tenant_id', $otherTenant->getKey())
        ->set('sepaMandate.sepa_mandate_type_enum', 'BASIC')
        ->call('save')
        ->assertReturned(false);

    expect(SepaMandate::query()->where('contact_id', $contact->getKey())->exists())->toBeFalse();
});
