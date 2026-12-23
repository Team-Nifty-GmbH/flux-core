<?php

use FluxErp\Console\Commands\Init\InitPermissions;
use FluxErp\Models\Employee;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use FluxErp\Models\User;
use FluxErp\Models\WorkTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;

class SearchPersonnelDataCustomWorkTime extends Model
{
    protected $table = 'work_times';
}

beforeEach(function (): void {
    grantModelPermissions($this->user);

    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'base_salary' => 4321.5,
        'iban' => 'DE89370400440532013000',
        'is_active' => true,
    ]);
});

test('employee search returns only the label fields without the personnel data permission', function (): void {
    $response = $this->post(route('search', Employee::class), [
        'selected' => [$this->employee->getKey()],
        'fields' => ['base_salary', 'iban', 'date_of_birth'],
        'appends' => ['base_salary'],
    ]);

    $response->assertOk();

    expect(array_keys($response->json('0')))->toEqualCanonicalizing(['id', 'label', 'description', 'image']);
});

test('employee search keeps simple filters without the personnel data permission', function (): void {
    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Former',
        'lastname' => 'Employee',
        'is_active' => false,
    ]);

    $response = $this->post(route('search', Employee::class), [
        'search' => '',
        'where' => [['is_active', '=', true]],
    ]);

    $response->assertOk();

    expect(collect($response->json())->pluck('id')->all())->toBe([$this->employee->getKey()]);
});

test('employee search matches only the name without the personnel data permission', function (): void {
    $response = $this->post(route('search', Employee::class), ['search' => '4321']);

    $response->assertOk();
    expect($response->json())->toBeEmpty();

    $response = $this->post(route('search', Employee::class), ['search' => 'Test Empl']);

    $response->assertOk();
    expect(collect($response->json())->pluck('id')->all())->toBe([$this->employee->getKey()]);
});

test('employee search refuses other columns without the personnel data permission', function (array $parameters): void {
    $this->post(route('search', Employee::class), $parameters)->assertForbidden();
})->with([
    'where' => [['search' => '', 'where' => [['base_salary', '>', 4000]]]],
    'whereIn' => [['search' => '', 'whereIn' => [['base_salary', [4321.5]]]]],
    'option-value' => [['selected' => ['4321.5'], 'option-value' => 'base_salary']],
]);

test('other personnel models are not searchable without the personnel data permission', function (string $model): void {
    $this->post(route('search', $model), ['search' => '', 'searchFields' => ['id']])
        ->assertForbidden();
})->with([
    'absence_request',
    'employee_balance_adjustment',
    'employee_change_request',
    'employee_day',
    'work_time',
    'work_time_surcharge',
]);

test('a customized personnel model that does not extend the core model stays protected', function (): void {
    app()->bind(WorkTime::class, SearchPersonnelDataCustomWorkTime::class);

    $this->post(route('search', 'work_time'), ['search' => '', 'searchFields' => ['id']])
        ->assertForbidden();
});

test('personnel models are not reachable through relations without the personnel data permission', function (): void {
    $this->employee->update(['user_id' => $this->user->getKey()]);

    $this->post(route('search', User::class), [
        'selected' => [$this->user->getKey()],
        'fields' => ['employee'],
    ])->assertForbidden();

    $this->post(route('search', User::class), [
        'search' => '',
        'searchFields' => ['employee.base_salary'],
    ])->assertForbidden();
});

test('search never returns encrypted attributes', function (): void {
    $this->user->givePermissionTo(Permission::findOrCreate('search.personnel-data', 'web'));

    $response = $this->post(route('search', Employee::class), [
        'selected' => [$this->employee->getKey()],
        'fields' => ['firstname', 'iban'],
    ]);

    $response->assertOk();

    expect($response->json('0'))
        ->toHaveKey('firstname')
        ->not->toHaveKey('iban');
});

test('personnel models are searchable with the personnel data permission', function (): void {
    $this->user->givePermissionTo(Permission::findOrCreate('search.personnel-data', 'web'));
    $workTime = WorkTime::factory()->create(['user_id' => $this->user->getKey()]);

    $this->post(route('search', 'work_time'), ['search' => '', 'searchFields' => ['id']])
        ->assertOk()
        ->assertJsonPath('0.id', $workTime->getKey());
});

test('init permissions grants the personnel data permission to roles that can open employees', function (): void {
    Artisan::call(InitPermissions::class);

    Permission::query()->where('name', 'search.personnel-data')->delete();
    $hr = Role::query()->create(['name' => 'HR', 'guard_name' => 'web']);
    $hr->givePermissionTo(route_to_permission('human-resources.employees.id', false));
    $staff = Role::query()->create(['name' => 'Staff', 'guard_name' => 'web']);

    Artisan::call(InitPermissions::class);

    expect($hr->refresh()->hasPermissionTo('search.personnel-data'))->toBeTrue()
        ->and($staff->refresh()->hasPermissionTo('search.personnel-data'))->toBeFalse();

    $hr->revokePermissionTo('search.personnel-data');
    Artisan::call(InitPermissions::class);

    expect($hr->refresh()->hasPermissionTo('search.personnel-data'))->toBeFalse();
});
