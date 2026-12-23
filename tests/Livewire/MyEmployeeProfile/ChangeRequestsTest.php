<?php

use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Livewire\MyEmployeeProfile\ChangeRequests;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeChangeRequest;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    Notification::fake();

    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'street' => 'Altweg 1',
        'city' => 'Altstadt',
        'iban' => 'DE89370400440532013000',
        'social_security_number' => '12150590M123',
        'is_active' => true,
    ]);

    $this->otherEmployee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Erika',
        'lastname' => 'Musterfrau',
        'street' => 'Fremdweg 9',
        'is_active' => true,
    ]);
});

test('renders successfully', function (): void {
    Livewire::test(ChangeRequests::class)
        ->assertOk();
});

test('the form is prefilled with the current values of the own employee', function (): void {
    Livewire::test(ChangeRequests::class)
        ->call('edit')
        ->assertOk()
        ->assertSet('proposal.street', 'Altweg 1')
        ->assertSet('proposal.iban', 'DE89370400440532013000')
        ->assertSet('proposal.social_security_number', '12150590M123')
        ->assertSet('proposal.firstname', 'Max');
});

test('only the changed fields are sent with the request', function (): void {
    Livewire::test(ChangeRequests::class)
        ->call('edit')
        ->set('proposal.street', 'Neuweg 2')
        ->set('proposal.iban', 'DE02120300000000202051')
        ->call('save')
        ->assertOk()
        ->assertReturned(true);

    $changeRequest = app(EmployeeChangeRequest::class)->query()->sole();

    expect($changeRequest->employee_id)->toBe($this->employee->getKey())
        ->and($changeRequest->state)->toBe(EmployeeChangeRequestStateEnum::Pending)
        ->and($changeRequest->data)->toBe([
            'street' => 'Neuweg 2',
            'iban' => 'DE02120300000000202051',
        ])
        ->and($this->employee->refresh()->street)->toBe('Altweg 1');
});

test('nothing is sent when no value differs', function (): void {
    Livewire::test(ChangeRequests::class)
        ->call('edit')
        ->call('save')
        ->assertOk()
        ->assertReturned(false)
        ->assertToastNotification(type: 'warning');

    expect(app(EmployeeChangeRequest::class)->query()->count())->toBe(0);
});

test('an unchanged iban typed with spaces and lower case is not a change', function (): void {
    Livewire::test(ChangeRequests::class)
        ->call('edit')
        ->set('proposal.iban', 'de89 3704 0044 0532 0130 00')
        ->call('save')
        ->assertReturned(false)
        ->assertToastNotification(type: 'warning');

    expect(app(EmployeeChangeRequest::class)->query()->count())->toBe(0);
});

test('a request always lands on the own employee', function (): void {
    Livewire::test(ChangeRequests::class)
        ->call('edit')
        ->set('proposal.employee_id', $this->otherEmployee->getKey())
        ->set('proposal.street', 'Neuweg 2')
        ->call('save')
        ->assertReturned(true);

    expect(app(EmployeeChangeRequest::class)->query()->pluck('employee_id')->all())
        ->toBe([$this->employee->getKey()])
        ->and(
            app(EmployeeChangeRequest::class)
                ->query()
                ->sole()
                ->data
        )
        ->toBe(['street' => 'Neuweg 2']);
});

test('the list shows only the requests of the own employee', function (): void {
    $own = app(EmployeeChangeRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'data' => ['city' => 'Neustadt'],
        'previous_data' => ['city' => 'Altstadt'],
        'state' => EmployeeChangeRequestStateEnum::Pending,
    ]);
    app(EmployeeChangeRequest::class)->create([
        'employee_id' => $this->otherEmployee->getKey(),
        'data' => ['city' => 'Anderswo'],
        'previous_data' => ['city' => null],
        'state' => EmployeeChangeRequestStateEnum::Pending,
    ]);

    $rows = Livewire::test(ChangeRequests::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting()['data'];

    expect(array_column($rows, 'id'))->toBe([$own->getKey()])
        ->and($rows[0]['changed_fields'])->toBe('City');
});

test('an employee with a salutation can file a request', function (): void {
    $this->employee->update(['salutation' => 'mr']);

    Livewire::test(ChangeRequests::class)
        ->call('edit')
        ->assertOk()
        ->assertSet('proposal.salutation', 'mr')
        ->set('proposal.salutation', 'mrs')
        ->call('save')
        ->assertOk()
        ->assertReturned(true);

    expect(EmployeeChangeRequest::query()->sole())
        ->data->toBe(['salutation' => 'mrs'])
        ->previous_data->toBe(['salutation' => 'mr']);
});
