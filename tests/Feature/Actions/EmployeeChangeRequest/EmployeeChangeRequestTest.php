<?php

use FluxErp\Actions\Employee\UpdateEmployee;
use FluxErp\Actions\EmployeeChangeRequest\ApproveEmployeeChangeRequest;
use FluxErp\Actions\EmployeeChangeRequest\CreateEmployeeChangeRequest;
use FluxErp\Actions\EmployeeChangeRequest\RejectEmployeeChangeRequest;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\EmployeeDepartment;
use FluxErp\Models\Permission;
use FluxErp\Models\Tenant;
use FluxErp\Models\Token;
use FluxErp\Models\User;
use FluxErp\Notifications\Employee\EmployeeChangeRequestApprovedNotification;
use FluxErp\Notifications\Employee\EmployeeChangeRequestCreatedNotification;
use FluxErp\Notifications\Employee\EmployeeChangeRequestRejectedNotification;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;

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
        'user_id' => $this->user->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'street' => 'Altweg 1',
        'iban' => 'DE89370400440532013000',
        'employment_date' => '2020-01-01',
        'supervisor_id' => $supervisor->getKey(),
    ]);

    $this->propose = fn (array $data): EmployeeChangeRequest => CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => $data,
    ])
        ->actingAs($this->user)
        ->validate()
        ->execute();
});

test('an employee proposes a change and the approver is notified', function (): void {
    $changeRequest = ($this->propose)([
        'street' => 'Neuweg 2',
        'iban' => 'DE02120300000000202051',
    ]);

    expect($changeRequest->state)->toBe(EmployeeChangeRequestStateEnum::Pending)
        ->and($changeRequest->data)
        ->toBe(['street' => 'Neuweg 2', 'iban' => 'DE02120300000000202051'])
        ->and($this->employee->refresh()->street)->toBe('Altweg 1')
        ->and(
            DB::table('employee_change_requests')
                ->value('data')
        )
        ->not->toContain('DE02120300000000202051');

    Notification::assertSentTo(
        $this->supervisorUser,
        EmployeeChangeRequestCreatedNotification::class
    );
});

test('the current values of the proposed fields are kept encrypted as snapshot', function (): void {
    $changeRequest = ($this->propose)([
        'street' => 'Neuweg 2',
        'iban' => 'DE02120300000000202051',
    ]);

    expect($changeRequest->previous_data)
        ->toBe(['street' => 'Altweg 1', 'iban' => 'DE89370400440532013000'])
        ->and(
            DB::table('employee_change_requests')
                ->value('previous_data')
        )
        ->not->toContain('DE89370400440532013000');
});

test('fields outside the personal data and invalid values are refused', function (array $data): void {
    expect(fn () => ($this->propose)($data))->toThrow(ValidationException::class);

    expect(app(EmployeeChangeRequest::class)->query()->count())->toBe(0);
})
    ->with([
        'salary' => [['base_salary' => 99999]],
        'supervisor' => [['supervisor_id' => 1]],
        'invalid email' => [['email' => 'not an email']],
        'empty' => [[]],
    ]);

test('a request can only be filed for the own employee', function (): void {
    expect(fn () => CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['street' => 'Neuweg 2'],
    ])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class);

    expect(app(EmployeeChangeRequest::class)->query()->count())->toBe(0);
});

test('approving applies the proposed values and notifies the employee', function (): void {
    $changeRequest = ($this->propose)(['street' => 'Neuweg 2']);

    $changeRequest = ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute();

    expect($changeRequest->state)->toBe(EmployeeChangeRequestStateEnum::Approved)
        ->and($changeRequest->decided_by_id)->toBe($this->supervisorUser->getKey())
        ->and($changeRequest->decided_at)->not->toBeNull()
        ->and($this->employee->refresh()->street)->toBe('Neuweg 2');

    Notification::assertSentTo(
        $this->user,
        EmployeeChangeRequestApprovedNotification::class,
        fn (EmployeeChangeRequestApprovedNotification $notification): bool => $notification
            ->changeRequest
            ->is($changeRequest)
    );
    Notification::assertNotSentTo(
        $this->supervisorUser,
        EmployeeChangeRequestApprovedNotification::class
    );
});

test('rejecting keeps the employee unchanged, notifies the employee and a decided request is final', function (): void {
    $changeRequest = ($this->propose)(['street' => 'Neuweg 2']);

    $changeRequest = RejectEmployeeChangeRequest::make([
        'id' => $changeRequest->getKey(),
        'comment' => 'Wrong street',
    ])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute();

    expect($changeRequest->state)->toBe(EmployeeChangeRequestStateEnum::Rejected)
        ->and($changeRequest->comment)->toBe('Wrong street')
        ->and($this->employee->refresh()->street)->toBe('Altweg 1');

    Notification::assertSentTo($this->user, EmployeeChangeRequestRejectedNotification::class);
    Notification::assertNotSentTo(
        $this->supervisorUser,
        EmployeeChangeRequestRejectedNotification::class
    );

    expect(fn () => ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class);

    expect($this->employee->refresh()->street)->toBe('Altweg 1');
});

test('a request decided between validation and execution is not decided again', function (): void {
    $changeRequest = ($this->propose)(['street' => 'Neuweg 2']);

    $approve = ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate();

    RejectEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute();

    expect(fn () => $approve->execute())->toThrow(ValidationException::class);

    expect($changeRequest->refresh()->state)->toBe(EmployeeChangeRequestStateEnum::Rejected)
        ->and($this->employee->refresh()->street)->toBe('Altweg 1');
});

test('nobody decides on a request for their own employee', function (string $action): void {
    $changeRequest = ($this->propose)(['street' => 'Neuweg 2']);

    expect(fn () => $action::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->user)
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class);

    expect($changeRequest->refresh()->state)->toBe(EmployeeChangeRequestStateEnum::Pending)
        ->and($this->employee->refresh()->street)->toBe('Altweg 1');
})
    ->with([ApproveEmployeeChangeRequest::class, RejectEmployeeChangeRequest::class]);

test('approving needs the permission to update the employee', function (): void {
    Permission::findOrCreate('action.' . UpdateEmployee::name(), 'web');
    $changeRequest = ($this->propose)(['street' => 'Neuweg 2']);

    expect(fn () => ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute()
    )->toThrow(UnauthorizedException::class);

    expect($changeRequest->refresh()->state)->toBe(EmployeeChangeRequestStateEnum::Pending)
        ->and($this->employee->refresh()->street)->toBe('Altweg 1');

    $this->supervisorUser->givePermissionTo('action.' . UpdateEmployee::name());

    ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute();

    expect($this->employee->refresh()->street)->toBe('Neuweg 2');
});

test('the older of two requests for the same field is refused once the newer is approved', function (): void {
    $older = ($this->propose)(['street' => 'Neuweg 2']);
    $newer = ($this->propose)(['street' => 'Drittweg 3']);

    ApproveEmployeeChangeRequest::make(['id' => $newer->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute();

    expect(fn () => ApproveEmployeeChangeRequest::make(['id' => $older->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class);

    expect($older->refresh()->state)->toBe(EmployeeChangeRequestStateEnum::Pending)
        ->and($this->employee->refresh()->street)->toBe('Drittweg 3');
});

test('a request is refused when HR changed the field directly in the meantime', function (): void {
    $changeRequest = ($this->propose)(['street' => 'Neuweg 2']);

    UpdateEmployee::make(['id' => $this->employee->getKey(), 'street' => 'Personalweg 5'])
        ->validate()
        ->execute();

    expect(fn () => ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class);

    expect($this->employee->refresh()->street)->toBe('Personalweg 5');
});

test('an unchanged field outside the request does not block the approval', function (): void {
    $changeRequest = ($this->propose)(['iban' => 'DE02120300000000202051']);

    UpdateEmployee::make(['id' => $this->employee->getKey(), 'street' => 'Personalweg 5'])
        ->validate()
        ->execute();

    ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute();

    expect($this->employee->refresh()->iban)->toBe('DE02120300000000202051')
        ->and($this->employee->street)->toBe('Personalweg 5');
});

test('the approver skips the acting and inactive users', function (): void {
    $department = app(EmployeeDepartment::class)->create([
        'name' => 'Sales',
        'manager_employee_id' => $this->employee->getKey(),
    ]);
    $this->employee->update(['employee_department_id' => $department->getKey()]);

    ($this->propose)(['street' => 'Neuweg 2']);

    Notification::assertSentTo(
        $this->supervisorUser,
        EmployeeChangeRequestCreatedNotification::class
    );

    $this->supervisorUser->update(['is_active' => false]);
    Notification::fake();

    ($this->propose)(['street' => 'Drittweg 3']);

    Notification::assertNothingSent();
});

test('the notification names changed fields without the id suffix', function (): void {
    $changeRequest = ($this->propose)([
        'country_id' => Country::factory()
            ->create([
                'language_id' => $this->defaultLanguage->getKey(),
                'currency_id' => Currency::default()->getKey(),
            ])
            ->getKey(),
    ]);

    $payload = EmployeeChangeRequestCreatedNotification::make($changeRequest)
        ->toArray($this->supervisorUser);

    expect($payload['description'])->toBe(__('Country'));
});

test('a token can not file a request for the user with the same id', function (): void {
    $token = app(Token::class)->forceFill(['id' => $this->user->getKey(), 'name' => 'integration']);
    $token->save();

    expect(fn () => CreateEmployeeChangeRequest::make([
        'employee_id' => $this->employee->getKey(),
        'data' => ['street' => 'Neuweg 2'],
    ])
        ->actingAs($token)
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class);

    expect(app(EmployeeChangeRequest::class)->query()->count())->toBe(0);
});

test('without supervisor and manager the users allowed to approve are notified', function (): void {
    $this->employee->update(['supervisor_id' => null]);
    $permission = Permission::findOrCreate('action.' . ApproveEmployeeChangeRequest::name(), 'web');
    $approver = User::factory()->create(['is_active' => true]);
    $approver->givePermissionTo($permission);
    $inactive = User::factory()->create(['is_active' => false]);
    $inactive->givePermissionTo($permission);

    ($this->propose)(['street' => 'Neuweg 2']);

    Notification::assertSentTo($approver, EmployeeChangeRequestCreatedNotification::class);
    Notification::assertNotSentTo($inactive, EmployeeChangeRequestCreatedNotification::class);
    Notification::assertNotSentTo(
        $this->supervisorUser,
        EmployeeChangeRequestCreatedNotification::class
    );
});

test('approving applies only the changeable attributes of a request', function (): void {
    $changeRequest = ($this->propose)(['street' => 'Neuweg 2']);
    DB::table('employee_change_requests')
        ->where('id', $changeRequest->getKey())
        ->update([
            'data' => Illuminate\Support\Facades\Crypt::encryptString(
                json_encode(['street' => 'Neuweg 2', 'base_salary' => 99999])
            ),
        ]);
    $this->supervisorUser->givePermissionTo(
        Permission::findOrCreate('action.' . UpdateEmployee::name(), 'web')
    );

    ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute();

    $employee = $this->employee->refresh();

    expect($employee->street)->toBe('Neuweg 2')
        ->and($employee->base_salary)->not->toEqual(99999);
});

test('approving a changed salutation applies it', function (): void {
    $this->employee->update(['salutation' => 'mr']);
    $changeRequest = ($this->propose)(['salutation' => 'mrs']);

    ApproveEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->actingAs($this->supervisorUser)
        ->validate()
        ->execute();

    expect($this->employee->refresh()->getRawOriginal('salutation'))->toBe('mrs');
});

test('a supervisor who may not approve is skipped for the users who may', function (): void {
    $hrUser = User::factory()->create(['is_active' => true]);
    $hrUser->givePermissionTo([
        Permission::findOrCreate('action.' . ApproveEmployeeChangeRequest::name(), 'web'),
        Permission::findOrCreate('action.' . UpdateEmployee::name(), 'web'),
    ]);

    ($this->propose)(['street' => 'Neuweg 2']);

    Notification::assertSentTo($hrUser, EmployeeChangeRequestCreatedNotification::class);
    Notification::assertNotSentTo($this->supervisorUser, EmployeeChangeRequestCreatedNotification::class);
});

test('users of another tenant are neither notified nor able to reject', function (): void {
    $this->employee->update(['supervisor_id' => null]);
    $permission = Permission::findOrCreate('action.' . ApproveEmployeeChangeRequest::name(), 'web');
    $foreignUser = User::factory()->create(['is_active' => true]);
    $foreignUser->givePermissionTo($permission);
    $foreignUser->tenants()->sync([Tenant::factory()->create()->getKey()]);

    $changeRequest = ($this->propose)(['street' => 'Neuweg 2']);

    Notification::assertNotSentTo($foreignUser, EmployeeChangeRequestCreatedNotification::class);

    $this->actingAs($foreignUser, 'web');
    Context::forget('user_tenant_ids');

    expect(fn () => RejectEmployeeChangeRequest::make(['id' => $changeRequest->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class);

    expect(DB::table('employee_change_requests')->value('state'))->toBe('pending');
});
