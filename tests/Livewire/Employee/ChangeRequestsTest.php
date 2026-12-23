<?php

use FluxErp\Actions\EmployeeChangeRequest\ApproveEmployeeChangeRequest;
use FluxErp\Actions\EmployeeChangeRequest\CreateEmployeeChangeRequest;
use FluxErp\Actions\EmployeeChangeRequest\RejectEmployeeChangeRequest;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Livewire\Employee\ChangeRequests;
use FluxErp\Models\Employee;
use FluxErp\Models\Permission;
use FluxErp\Models\User;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->employeeUser = User::factory()->create(['is_active' => true]);
    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->employeeUser->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'street' => 'Altweg 1',
        'iban' => 'DE89370400440532013000',
        'is_active' => true,
    ]);

    $this->changeRequest = CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['street' => 'Neuweg 2'],
    ])
        ->actingAs($this->employeeUser)
        ->validate()
        ->execute();
});

test('renders successfully', function (): void {
    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->assertOk();
});

test('show lists the value at filing time and the proposed value of every field', function (): void {
    $this->employee->update(['street' => 'Personalweg 5']);

    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->assertOk()
        ->assertSet('changeRequest.state', 'pending')
        ->assertSet('changeRequest.changes', [
            ['label' => 'Street', 'current' => 'Altweg 1', 'proposed' => 'Neuweg 2'],
        ]);
});

test('show displays an encrypted current value in plain text', function (): void {
    $changeRequest = CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['iban' => 'DE02120300000000202051'],
    ])
        ->actingAs($this->employeeUser)
        ->validate()
        ->execute();

    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $changeRequest->getKey())
        ->assertSet('changeRequest.changes', [
            [
                'label' => 'Iban',
                'current' => 'DE89370400440532013000',
                'proposed' => 'DE02120300000000202051',
            ],
        ]);
});

test('a request of another employee cannot be opened', function (): void {
    $otherEmployee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Erika',
        'lastname' => 'Musterfrau',
        'is_active' => true,
    ]);

    Livewire::test(ChangeRequests::class, ['employeeId' => $otherEmployee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->assertNotFound();
});

test('approving applies the proposed value and clears the request from the component', function (): void {
    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->call('approve')
        ->assertOk()
        ->assertReturned(true)
        ->assertSet('changeRequest', [])
        ->assertSet('comment', null);

    expect($this->employee->refresh()->street)->toBe('Neuweg 2')
        ->and($this->changeRequest->refresh()->state)
        ->toBe(EmployeeChangeRequestStateEnum::Approved)
        ->and($this->changeRequest->decided_by_id)->toBe($this->user->getKey());
});

test('rejecting stores the comment and leaves the employee unchanged', function (): void {
    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->set('comment', 'Bitte Meldebescheinigung nachreichen')
        ->call('reject')
        ->assertOk()
        ->assertReturned(true)
        ->assertSet('changeRequest', []);

    expect($this->employee->refresh()->street)->toBe('Altweg 1')
        ->and($this->changeRequest->refresh()->state)
        ->toBe(EmployeeChangeRequestStateEnum::Rejected)
        ->and($this->changeRequest->comment)->toBe('Bitte Meldebescheinigung nachreichen');
});

test('closing the modal clears the request from the component', function (): void {
    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->call('resetChangeRequest')
        ->assertSet('changeRequest', [])
        ->assertSet('comment', null);
});

test('a decided request cannot be decided again', function (): void {
    $this->changeRequest->update(['state' => EmployeeChangeRequestStateEnum::Rejected]);

    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->call('approve')
        ->assertOk()
        ->assertReturned(false);

    expect($this->employee->refresh()->street)->toBe('Altweg 1');
});

test('the raw request data is not offered as column', function (): void {
    $cols = Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->instance()
        ->getAvailableCols();

    expect($cols)->toContain('state')
        ->not->toContain('data')
        ->not->toContain('previous_data');
});

test('does not accept another employee from the client', function (): void {
    $otherEmployee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Erika',
        'lastname' => 'Musterfrau',
        'is_active' => true,
    ]);

    expect(
        fn () => Livewire::test(
            ChangeRequests::class,
            ['employeeId' => $this->employee->getKey()]
        )
            ->set('employeeId', $otherEmployee->getKey())
    )->toThrow(CannotUpdateLockedPropertyException::class);
});

test('show discloses nothing without the permission to decide', function (): void {
    Permission::findOrCreate('action.' . ApproveEmployeeChangeRequest::name(), 'web');
    Permission::findOrCreate('action.' . RejectEmployeeChangeRequest::name(), 'web');

    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->assertSet('changeRequest', []);

    $this->user->givePermissionTo('action.' . RejectEmployeeChangeRequest::name());

    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->assertSet('changeRequest.id', $this->changeRequest->getKey());
});
