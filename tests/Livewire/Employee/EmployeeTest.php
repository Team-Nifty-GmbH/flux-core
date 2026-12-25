<?php

use FluxErp\Livewire\Employee\Employee;
use FluxErp\Livewire\Forms\EmployeeForm;
use FluxErp\Models\Employee as EmployeeModel;
use FluxErp\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('renders successfully', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->assertOk()
        ->set('tab', 'employee.general')
        ->assertSee(__('Salary Type'));
});

test('mount fills form with employee data', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'email' => 'max@example.com',
        'is_active' => true,
    ]);

    Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->assertOk()
        ->assertSet('employee.id', $employee->getKey())
        ->assertSet('employee.firstname', 'Max')
        ->assertSet('employee.lastname', 'Mustermann')
        ->assertSet('employee.email', 'max@example.com');
});

test('can update employee via save', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'employment_date' => now()->subYear()->format('Y-m-d'),
        'is_active' => true,
    ]);

    Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->set('employee.firstname', 'Updated')
        ->set('employee.lastname', 'Name')
        ->call('save')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true);

    $employee->refresh();
    expect($employee->firstname)->toEqual('Updated');
    expect($employee->lastname)->toEqual('Name');
});

test('save validates required fields', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->set('employee.firstname', '')
        ->set('employee.lastname', '')
        ->call('save')
        ->assertReturned(false);
});

test('resetForm reloads employee data from database', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Original',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->set('employee.firstname', 'Changed')
        ->call('resetForm')
        ->assertSet('employee.firstname', 'Original')
        ->assertSet('employee.lastname', 'Employee');
});

test('can link a user to the employee via the general form', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Link',
        'lastname' => 'Form',
        'employment_date' => now()->subYear()->format('Y-m-d'),
        'is_active' => true,
    ]);

    $user = User::factory()->create(['is_active' => true]);
    $user->tenants()->attach($this->dbTenant->getKey());

    Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->set('employee.user_id', $user->getKey())
        ->call('save')
        ->assertHasNoErrors();

    expect($employee->refresh()->user_id)->toBe($user->getKey());
});

test('saving a stale general form keeps a user linked meanwhile', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Keep',
        'lastname' => 'Link',
        'employment_date' => now()->subYear()->format('Y-m-d'),
        'is_active' => true,
    ]);

    $component = Livewire::test(Employee::class, ['id' => $employee->getKey()]);

    $user = User::factory()->create(['is_active' => true]);
    $employee->update(['user_id' => $user->getKey()]);

    $component
        ->set('employee.firstname', 'Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect($employee->refresh())
        ->user_id->toBe($user->getKey())
        ->firstname->toBe('Renamed');
});

test('saving a stale general form keeps a link changed or removed meanwhile', function (bool $relink): void {
    $loadedUser = User::factory()->create(['is_active' => true]);
    $loadedUser->tenants()->attach($this->dbTenant->getKey());

    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $loadedUser->getKey(),
        'firstname' => 'Loaded',
        'lastname' => 'Link',
        'employment_date' => now()->subYear()->format('Y-m-d'),
        'is_active' => true,
    ]);

    $component = Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->assertSet('employee.user_id', $loadedUser->getKey());

    $newUserId = $relink ? User::factory()->create(['is_active' => true])->getKey() : null;
    $employee->update(['user_id' => $newUserId]);

    $component
        ->set('employee.firstname', 'Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect($employee->refresh())
        ->user_id->toBe($newUserId)
        ->firstname->toBe('Renamed');
})->with([
    'changed' => true,
    'removed' => false,
]);

test('every field on the general tab is bound to a property of the employee form', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'employment_date' => now()->subYear()->format('Y-m-d'),
        'is_active' => true,
    ]);

    $component = Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->set('tab', 'employee.general');

    preg_match_all('/wire:model(?:\.[a-z0-9]+)*="employee\.([a-z_]+)/', $component->html(), $matches);

    expect($matches[1])->toContain('phone_mobile');

    foreach (array_unique($matches[1]) as $property) {
        expect(property_exists(EmployeeForm::class, $property))->toBeTrue("employee.{$property} is not a form property");
    }

    $component->set('employee.phone_mobile', '+49 170 1234567')
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($employee->refresh()->phone_mobile)->toEqual('+49 170 1234567');
});

test('stores an uploaded photo as the avatar of the employee', function (): void {
    Storage::fake('public');
    Storage::fake('local');

    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    $component = Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->set('avatar', UploadedFile::fake()->image('photo.jpg'))
        ->assertOk()
        ->assertHasNoErrors();

    $media = $employee->refresh()->getFirstMedia('avatar');

    expect($media?->file_name)->toBe('photo.jpg')
        ->and($component->get('avatar'))->toBe($employee->getAvatarUrl());
});

test('does not store a file that is not an image as the avatar of the employee', function (): void {
    Storage::fake('public');
    Storage::fake('local');

    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->set('avatar', UploadedFile::fake()->createWithContent('notes.txt', 'plain text'))
        ->assertOk();

    expect($employee->refresh()->getFirstMedia('avatar'))->toBeNull();
});
