<?php

use FluxErp\Actions\Address\DeleteAddress;
use FluxErp\Actions\Contact\CreateContact;
use FluxErp\Actions\Contact\DeleteContact;
use FluxErp\Actions\Contact\UpdateContact;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Models\Activity;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Tenant;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

test('create contact with defaults', function (): void {
    $contact = CreateContact::make([])
        ->validate()->execute();

    expect($contact)
        ->toBeInstanceOf(Contact::class)
        ->customer_number->not->toBeNull()
        ->payment_type_id->not->toBeNull()
        ->price_list_id->not->toBeNull();
});

test('create contact with main address', function (): void {
    $contact = CreateContact::make([
        'main_address' => [
            'company' => 'Test Corp',
            'firstname' => 'John',
            'lastname' => 'Doe',
        ],
    ])->validate()->execute();

    expect($contact->mainAddress)
        ->not->toBeNull()
        ->company->toBe('Test Corp');
});

test('create contact with tenant attachment', function (): void {
    $contact = CreateContact::make([
        'tenants' => [$this->dbTenant->getKey()],
    ])->validate()->execute();

    expect($contact->tenants)->toHaveCount(1);
});

test('create contact validates payment_type for tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    $paymentType = PaymentType::factory()
        ->hasAttached($otherTenant, relationship: 'tenants')
        ->create();

    CreateContact::assertValidationErrors([
        'payment_type_id' => $paymentType->getKey(),
        'tenants' => [$this->dbTenant->getKey()],
    ], 'payment_type_id');
});

test('update contact', function (): void {
    $contact = Contact::factory()->create();

    $updated = UpdateContact::make([
        'id' => $contact->getKey(),
        'customer_number' => 'K-99999',
    ])->validate()->execute();

    expect($updated->customer_number)->toBe('K-99999');
});

test('update contact rejects duplicate customer_number', function (): void {
    $contact1 = Contact::factory()->create(['customer_number' => 'K-11111']);
    $contact2 = Contact::factory()->create();

    UpdateContact::assertValidationErrors([
        'id' => $contact2->getKey(),
        'customer_number' => 'K-11111',
    ], 'customer_number');
});

test('delete contact', function (): void {
    $contact = Contact::factory()->create();

    $result = DeleteContact::make(['id' => $contact->getKey()])
        ->validate()->execute();

    expect($result)->toBeTrue();
    expect(Contact::query()->whereKey($contact->getKey())->exists())->toBeFalse();
});

test('delete contact deletes it exactly once', function (): void {
    $contact = Contact::factory()->create();
    Address::factory()->create(['contact_id' => $contact->getKey()]);

    $deletedEvents = 0;
    Event::listen('eloquent.deleted: ' . $contact::class, function () use (&$deletedEvents): void {
        $deletedEvents++;
    });

    $softDeleteQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$softDeleteQueries): void {
        if (str_starts_with($query->sql, 'update `contacts` set `deleted_at`')) {
            $softDeleteQueries++;
        }
    });

    DeleteContact::make(['id' => $contact->getKey()])
        ->validate()->execute();

    expect($deletedEvents)->toBe(1)
        ->and($softDeleteQueries)->toBe(1)
        ->and(
            Activity::query()
                ->where('subject_type', $contact->getMorphClass())
                ->where('subject_id', $contact->getKey())
                ->where('event', 'deleted')
                ->count()
        )->toBe(1)
        ->and(Contact::onlyTrashed()->whereKey($contact->getKey())->exists())->toBeTrue()
        ->and(Address::query()->where('contact_id', $contact->getKey())->exists())->toBeFalse();
});

test('deleting the last address deletes its contact once', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);

    $deletedEvents = 0;
    Event::listen('eloquent.deleted: ' . $contact::class, function () use (&$deletedEvents): void {
        $deletedEvents++;
    });

    DeleteAddress::make(['id' => $address->getKey()])
        ->validate()->execute();

    expect($deletedEvents)->toBe(1)
        ->and(
            Activity::query()
                ->where('subject_type', $contact->getMorphClass())
                ->where('subject_id', $contact->getKey())
                ->where('event', 'deleted')
                ->count()
        )->toBe(1)
        ->and(Contact::onlyTrashed()->whereKey($contact->getKey())->exists())->toBeTrue();
});

test('a default payment type the rules reject is not put on a new contact', function (): void {
    PaymentType::query()->update(['is_default' => false]);
    PaymentType::factory()->create([
        'is_default' => true,
        'is_active' => true,
        'is_sales' => false,
    ]);

    $contact = CreateContact::make([])
        ->validate()
        ->execute();

    expect($contact)->toBeInstanceOf(Contact::class)
        ->and($contact->payment_type_id)->toBeNull();
});

test('create contact creates an inline discount for the contact', function (): void {
    $contact = CreateContact::make([
        'discounts' => [
            ['discount' => 0.1, 'is_percentage' => true, 'sort_number' => 0],
        ],
    ])
        ->validate()
        ->execute();

    $discount = $contact->discounts()->sole();

    expect($discount)
        ->discount->toEqual(0.1)
        ->model_type->toBe(morph_alias(Contact::class))
        ->model_id->toBe($contact->getKey());
});

test('update contact keeps a new inline discount', function (): void {
    $contact = Contact::factory()->create();

    $action = UpdateContact::make([
        'id' => $contact->getKey(),
        'discounts' => [
            ['discount' => 0.1, 'is_percentage' => true, 'sort_number' => 0],
        ],
    ])
        ->validate();

    expect($action->getData('discounts'))
        ->toBe([['sort_number' => 0, 'is_percentage' => true, 'discount' => 0.1]]);
});

test('update contact rejects an inline discount without its required fields', function (): void {
    $contact = Contact::factory()->create();

    UpdateContact::assertValidationErrors([
        'id' => $contact->getKey(),
        'discounts' => [
            ['discount' => 0.1],
        ],
    ], ['discounts.0.is_percentage', 'discounts.0.sort_number']);
});

test('update contact keeps a new inline discount sent with a null id', function (): void {
    $contact = Contact::factory()->create();

    $action = UpdateContact::make([
        'id' => $contact->getKey(),
        'discounts' => [
            ['id' => null, 'discount' => 0.1, 'is_percentage' => true, 'sort_number' => 0],
        ],
    ])
        ->validate();

    expect($action->getData('discounts'))
        ->toBe([['id' => null, 'sort_number' => 0, 'is_percentage' => true, 'discount' => 0.1]]);
});

test('update contact sets an expense ledger account of its tenant', function (): void {
    $contact = Contact::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    UpdateContact::make([
        'id' => $contact->getKey(),
        'expense_ledger_account_id' => $ledgerAccount->getKey(),
    ])->validate()->execute();

    expect($contact->refresh()->expense_ledger_account_id)->toBe($ledgerAccount->getKey());
});

test('update contact rejects a ledger account that is no expense account', function (): void {
    $contact = Contact::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Revenue,
    ]);

    UpdateContact::assertValidationErrors([
        'id' => $contact->getKey(),
        'expense_ledger_account_id' => $ledgerAccount->getKey(),
    ], 'expense_ledger_account_id');

    expect($contact->refresh()->expense_ledger_account_id)->toBeNull();
});

test('update contact rejects an expense account of a tenant the contact does not belong to', function (): void {
    $contact = Contact::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => Tenant::factory()->create()->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    UpdateContact::assertValidationErrors([
        'id' => $contact->getKey(),
        'expense_ledger_account_id' => $ledgerAccount->getKey(),
    ], 'expense_ledger_account_id');

    expect($contact->refresh()->expense_ledger_account_id)->toBeNull();
});

test('create contact rejects an expense account of another tenant', function (): void {
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => Tenant::factory()->create()->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    CreateContact::assertValidationErrors([
        'tenants' => [$this->dbTenant->getKey()],
        'expense_ledger_account_id' => $ledgerAccount->getKey(),
    ], 'expense_ledger_account_id');
});

test('create contact reports a foreign payment type and a foreign expense account at once', function (): void {
    $otherTenant = Tenant::factory()->create();
    $paymentType = PaymentType::factory()
        ->hasAttached($otherTenant, relationship: 'tenants')
        ->create(['is_active' => true, 'is_sales' => true]);
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => $otherTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    CreateContact::assertValidationErrors([
        'tenants' => [$this->dbTenant->getKey()],
        'payment_type_id' => $paymentType->getKey(),
        'expense_ledger_account_id' => $ledgerAccount->getKey(),
    ], ['payment_type_id', 'expense_ledger_account_id']);
});

test('update contact keeps saving a contact whose stored expense account belongs to another tenant', function (): void {
    $contact = Contact::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => Tenant::factory()->create()->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);
    Contact::query()->whereKey($contact->getKey())->update(['expense_ledger_account_id' => $ledgerAccount->getKey()]);

    UpdateContact::make([
        'id' => $contact->getKey(),
        'expense_ledger_account_id' => $ledgerAccount->getKey(),
        'customer_number' => 'K-LEGACY',
    ])->validate()->execute();

    expect($contact->refresh()->customer_number)->toBe('K-LEGACY');
});

test('update contact sets an expense ledger account per tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    $contact = Contact::factory()
        ->hasAttached([$this->dbTenant, $otherTenant], relationship: 'tenants')
        ->create();
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => $otherTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    UpdateContact::make([
        'id' => $contact->getKey(),
        'expense_ledger_accounts' => [
            [
                'tenant_id' => $otherTenant->getKey(),
                'expense_ledger_account_id' => $ledgerAccount->getKey(),
            ],
        ],
    ])->validate()->execute();

    expect($contact->expenseLedgerAccountIdFor($otherTenant->getKey()))
        ->toBe($ledgerAccount->getKey())
        ->and($contact->expenseLedgerAccountIdFor($this->dbTenant->getKey()))->toBeNull();
});

test('update contact rejects a per tenant expense account of a different tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    $contact = Contact::factory()
        ->hasAttached([$this->dbTenant, $otherTenant], relationship: 'tenants')
        ->create();
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    UpdateContact::assertValidationErrors([
        'id' => $contact->getKey(),
        'expense_ledger_accounts' => [
            [
                'tenant_id' => $otherTenant->getKey(),
                'expense_ledger_account_id' => $ledgerAccount->getKey(),
            ],
        ],
    ], 'expense_ledger_accounts.0.expense_ledger_account_id');

    expect($contact->expenseLedgerAccountIdFor($otherTenant->getKey()))->toBeNull();
});

test('update contact rejects a per tenant expense account for a tenant the contact does not belong to', function (): void {
    $otherTenant = Tenant::factory()->create();
    $contact = Contact::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => $otherTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    UpdateContact::assertValidationErrors([
        'id' => $contact->getKey(),
        'expense_ledger_accounts' => [
            [
                'tenant_id' => $otherTenant->getKey(),
                'expense_ledger_account_id' => $ledgerAccount->getKey(),
            ],
        ],
    ], 'expense_ledger_accounts.0.tenant_id');
});

test('update contact rejects a per tenant ledger account that is no expense account', function (): void {
    $contact = Contact::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Revenue,
    ]);

    UpdateContact::assertValidationErrors([
        'id' => $contact->getKey(),
        'expense_ledger_accounts' => [
            [
                'tenant_id' => $this->dbTenant->getKey(),
                'expense_ledger_account_id' => $ledgerAccount->getKey(),
            ],
        ],
    ], 'expense_ledger_accounts.0.expense_ledger_account_id');
});

test('the expense ledger account of a tenant falls back to the default account of the contact on that tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);
    $contact = Contact::factory()
        ->hasAttached([$this->dbTenant, $otherTenant], relationship: 'tenants')
        ->create(['expense_ledger_account_id' => $ledgerAccount->getKey()]);

    expect($contact->expenseLedgerAccountIdFor($this->dbTenant->getKey()))
        ->toBe($ledgerAccount->getKey())
        ->and($contact->expenseLedgerAccountIdFor($otherTenant->getKey()))->toBeNull();
});

test('create contact sets an expense ledger account per tenant', function (): void {
    $ledgerAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    $contact = CreateContact::make([
        'tenants' => [$this->dbTenant->getKey()],
        'expense_ledger_accounts' => [
            [
                'tenant_id' => $this->dbTenant->getKey(),
                'expense_ledger_account_id' => $ledgerAccount->getKey(),
            ],
        ],
    ])->validate()->execute();

    expect($contact->expenseLedgerAccountIdFor($this->dbTenant->getKey()))
        ->toBe($ledgerAccount->getKey());
});
