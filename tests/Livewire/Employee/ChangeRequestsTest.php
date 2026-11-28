<?php

use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Livewire\Employee\ChangeRequests;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeChangeRequest;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'street' => 'Altweg 1',
        'is_active' => true,
    ]);

    $this->changeRequest = app(EmployeeChangeRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'data' => ['street' => 'Neuweg 2'],
        'previous_data' => ['street' => 'Altweg 1'],
        'state' => EmployeeChangeRequestStateEnum::Pending,
    ]);
});

test('renders successfully', function (): void {
    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->assertOk();
});

test('show lists the current and the proposed value of every field', function (): void {
    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->assertOk()
        ->assertSet('changeRequest.state', 'pending')
        ->assertSet('changeRequest.changes', [
            ['label' => 'Street', 'current' => 'Altweg 1', 'proposed' => 'Neuweg 2'],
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

test('approving applies the proposed value to the employee', function (): void {
    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->call('approve')
        ->assertOk()
        ->assertReturned(true);

    expect($this->employee->refresh()->street)->toBe('Neuweg 2')
        ->and($this->changeRequest->refresh()->state)->toBe(EmployeeChangeRequestStateEnum::Approved)
        ->and($this->changeRequest->decided_by_id)->toBe($this->user->getKey());
});

test('rejecting stores the comment and leaves the employee unchanged', function (): void {
    Livewire::test(ChangeRequests::class, ['employeeId' => $this->employee->getKey()])
        ->call('show', $this->changeRequest->getKey())
        ->set('comment', 'Bitte Meldebescheinigung nachreichen')
        ->call('reject')
        ->assertOk()
        ->assertReturned(true);

    expect($this->employee->refresh()->street)->toBe('Altweg 1')
        ->and($this->changeRequest->refresh()->state)->toBe(EmployeeChangeRequestStateEnum::Rejected)
        ->and($this->changeRequest->comment)->toBe('Bitte Meldebescheinigung nachreichen');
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
