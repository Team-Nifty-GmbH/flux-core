<?php

use FluxErp\Actions\EmployeeChangeRequest\ApproveEmployeeChangeRequest;
use FluxErp\Actions\EmployeeChangeRequest\CreateEmployeeChangeRequest;
use FluxErp\Actions\EmployeeChangeRequest\RejectEmployeeChangeRequest;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\EmployeeDepartment;
use FluxErp\Models\User;
use FluxErp\Notifications\Employee\EmployeeChangeRequestCreatedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Notification::fake();

    $this->supervisorUser = User::factory()->create(['is_active' => true]);
    $supervisor = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Super',
        'lastname' => 'Visor',
        'user_id' => $this->supervisorUser->getKey(),
    ]);

    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'street' => 'Altweg 1',
        'iban' => 'DE89370400440532013000',
        'employment_date' => '2020-01-01',
        'supervisor_id' => $supervisor->getKey(),
    ]);
});

test('an employee proposes a change and the approver is notified', function (): void {
    $changeRequest = CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['street' => 'Neuweg 2', 'iban' => 'DE02120300000000202051'],
    ])
        ->validate()
        ->execute();

    expect($changeRequest->state)->toBe(EmployeeChangeRequestStateEnum::Pending)
        ->and($changeRequest->data)->toBe(['street' => 'Neuweg 2', 'iban' => 'DE02120300000000202051'])
        ->and($this->employee->refresh()->street)->toBe('Altweg 1')
        ->and(DB::table('employee_change_requests')->value('data'))->not->toContain('DE02120300000000202051');

    Notification::assertSentTo($this->supervisorUser, EmployeeChangeRequestCreatedNotification::class);
});

test('fields outside the personal data and invalid values are refused', function (array $data): void {
    expect(fn () => CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => $data,
    ])->validate()->execute())->toThrow(ValidationException::class);

    expect(app(EmployeeChangeRequest::class)->query()->count())->toBe(0);
})
    ->with([
        'salary' => [['base_salary' => 99999]],
        'supervisor' => [['supervisor_id' => 1]],
        'invalid email' => [['email' => 'not an email']],
        'empty' => [[]],
    ]);

test('approving applies the proposed values', function (): void {
    $changeRequest = CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['street' => 'Neuweg 2'],
    ])->validate()->execute();

    $changeRequest = ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute();

    expect($changeRequest->state)->toBe(EmployeeChangeRequestStateEnum::Approved)
        ->and($changeRequest->decided_by_id)->toBe($this->supervisorUser->getKey())
        ->and($changeRequest->decided_at)->not->toBeNull()
        ->and($this->employee->refresh()->street)->toBe('Neuweg 2');
});

test('rejecting keeps the employee unchanged and a decided request is final', function (): void {
    $changeRequest = CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['street' => 'Neuweg 2'],
    ])->validate()->execute();

    $changeRequest = RejectEmployeeChangeRequest::make([
        'id' => $changeRequest->getKey(),
        'comment' => 'Wrong street',
    ])->validate()->execute();

    expect($changeRequest->state)->toBe(EmployeeChangeRequestStateEnum::Rejected)
        ->and($changeRequest->comment)->toBe('Wrong street')
        ->and($this->employee->refresh()->street)->toBe('Altweg 1');

    expect(fn () => ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class);

    expect($this->employee->refresh()->street)->toBe('Altweg 1');
});

test('the approver skips the acting and inactive users', function (): void {
    $managerUser = User::factory()->create(['is_active' => true]);
    $manager = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Department',
        'lastname' => 'Manager',
        'user_id' => $managerUser->getKey(),
    ]);
    $department = app(EmployeeDepartment::class)->create([
        'name' => 'Sales',
        'manager_employee_id' => $manager->getKey(),
    ]);
    $this->employee->update(['employee_department_id' => $department->getKey()]);

    $this->actingAs($this->supervisorUser);
    CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['street' => 'Neuweg 2'],
    ])->validate()->execute();

    Notification::assertSentTo($managerUser, EmployeeChangeRequestCreatedNotification::class);
    Notification::assertNotSentTo($this->supervisorUser, EmployeeChangeRequestCreatedNotification::class);

    $this->supervisorUser->update(['is_active' => false]);
    $this->actingAs($this->user);
    Notification::fake();

    CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['street' => 'Drittweg 3'],
    ])->validate()->execute();

    Notification::assertSentTo($managerUser, EmployeeChangeRequestCreatedNotification::class);
    Notification::assertNotSentTo($this->supervisorUser, EmployeeChangeRequestCreatedNotification::class);
});

test('the notification names changed fields without the id suffix', function (): void {
    $changeRequest = CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['country_id' => Country::factory()->create([
            'language_id' => $this->defaultLanguage->getKey(),
            'currency_id' => Currency::default()->getKey(),
        ])->getKey()],
    ])->validate()->execute();

    $payload = EmployeeChangeRequestCreatedNotification::make($changeRequest)->toArray($this->supervisorUser);

    expect($payload['description'])->toBe(__('Country'));
});
