<?php

use FluxErp\Actions\PayrollRun\CalculatePayrollRun;
use FluxErp\Actions\PayrollRun\ClosePayrollRun;
use FluxErp\Actions\PayrollRun\CreatePayrollRun;
use FluxErp\Actions\PayrollRun\DeletePayrollRun;
use FluxErp\Actions\PayrollRun\ExportPayrollRun;
use FluxErp\Actions\PayrollRun\ReopenPayrollRun;
use FluxErp\Contracts\PayrollTarget;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Enums\SalaryTypeEnum;
use FluxErp\Livewire\PayrollRun\PayrollRun as PayrollRunView;
use FluxErp\Livewire\PayrollRun\PayrollRunLines;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
use FluxErp\Models\PayrollRun;
use FluxErp\Models\PayrollRunAbsence;
use FluxErp\Models\Permission;
use FluxErp\Models\Tenant;
use FluxErp\Models\WageType;
use FluxErp\Support\Payroll\PayrollTargetManager;
use Illuminate\Support\Facades\Context;
use Livewire\Livewire;

class LivewirePayrollRunTestTarget implements PayrollTarget
{
    public static function label(): string
    {
        return 'Livewire Test Target';
    }

    public function export(PayrollRun $run): array
    {
        return [
            'payroll.txt' => $run->lines->pluck('amount')->implode(';'),
        ];
    }
}

beforeEach(function (): void {
    app(WageType::class)->create(['name' => 'Salary', 'code' => '2000', 'is_base_salary' => true]);

    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
        'employment_date' => '2020-01-01',
        'salary_type' => SalaryTypeEnum::Monthly,
        'base_salary' => 3000,
    ]);

    $this->payrollRun = CreatePayrollRun::make([
        'tenant_id' => $this->dbTenant->getKey(),
        'period' => '2026-03-01',
    ])
        ->validate()
        ->execute();
});

test('renders successfully', function (): void {
    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->assertOk()
        ->assertSee(__('Recalculate'));
});

test('says that amounts are not prorated', function (): void {
    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->assertSee(__('Amounts are taken for the whole month. Joining or leaving within the month and salary components starting or ending within it are not prorated, the payroll service does that from the dates.'));
});

test('recalculate takes the current salary', function (): void {
    $this->employee->update(['base_salary' => 3500]);

    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->call('recalculate')
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect((float) $this->payrollRun->lines()->sole()->amount)->toBe(3500.0);
});

test('close freezes the run', function (): void {
    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->call('close')
        ->assertHasNoErrors()
        ->assertReturned(true)
        ->assertSet('payrollRunForm.state', PayrollRunStateEnum::Closed->value)
        ->assertDispatched('dataTableReload')
        ->assertDontSee(__('Recalculate'));

    $this->payrollRun->refresh();

    expect($this->payrollRun->state)->toBe(PayrollRunStateEnum::Closed)
        ->and($this->payrollRun->closed_at)->not->toBeNull();
});

test('delete removes an open run and returns to the list', function (): void {
    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->call('delete')
        ->assertRedirect(route('human-resources.payroll-runs'));

    $this->assertDatabaseMissing('payroll_runs', ['id' => $this->payrollRun->getKey()]);
});

test('export stores the files of the chosen target and downloads a single file', function (): void {
    app(PayrollTargetManager::class)
        ->register('livewire-test', LivewirePayrollRunTestTarget::class);
    ClosePayrollRun::make(['id' => $this->payrollRun->getKey()])->validate()->execute();

    $component = Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->assertSet('payrollTarget', 'livewire-test')
        ->assertSee('Livewire Test Target')
        ->call('export')
        ->assertHasNoErrors()
        ->assertReturned(true);

    $media = $this->payrollRun->refresh()->getMedia('exports');

    expect($media)->toHaveCount(1)
        ->and($media->first()->file_name)->toBe('payroll.txt')
        ->and(file_get_contents($media->first()->getPath()))->toBe('3000.00')
        ->and($this->payrollRun->payroll_target)->toBe('livewire-test');

    $component->assertSet('exports.0.file_name', 'payroll.txt')
        ->assertRedirectContains('download=1');
});

test('export is disabled without a registered target', function (): void {
    ClosePayrollRun::make(['id' => $this->payrollRun->getKey()])->validate()->execute();

    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->assertSee(__('No payroll target is installed. Install a payroll package to export the run.'));
});

test('lines table renders successfully', function (): void {
    Livewire::test(PayrollRunLines::class, ['payrollRunId' => $this->payrollRun->getKey()])
        ->assertOk();
});

test('lines table only lists the lines of its run', function (): void {
    $otherRun = CreatePayrollRun::make([
        'tenant_id' => $this->dbTenant->getKey(),
        'period' => '2026-04-01',
    ])
        ->validate()
        ->execute();

    $data = Livewire::test(PayrollRunLines::class, ['payrollRunId' => $this->payrollRun->getKey()])
        ->call('loadData')
        ->instance()
        ->getDataForTesting();

    expect(data_get($data, 'data'))->toHaveCount(1)
        ->and(data_get($data, 'data.0.id'))->toBe($this->payrollRun->lines()->sole()->getKey())
        ->and(data_get($data, 'data.0.id'))->not->toBe($otherRun->lines()->sole()->getKey());
});

test('a run of another tenant can not be opened and its lines stay hidden', function (): void {
    $otherTenant = Tenant::factory()->create();
    $otherRun = CreatePayrollRun::make([
        'tenant_id' => $otherTenant->getKey(),
        'period' => '2026-03-01',
    ])
        ->validate()
        ->execute();
    app(Employee::class)->create([
        'tenant_id' => $otherTenant->getKey(),
        'firstname' => 'Other',
        'lastname' => 'Tenant',
        'is_active' => true,
        'employment_date' => '2020-01-01',
        'salary_type' => SalaryTypeEnum::Monthly,
        'base_salary' => 5000,
    ]);
    CalculatePayrollRun::make(['id' => $otherRun->getKey()])->validate()->execute();

    $this->user->tenants()->sync([$this->dbTenant->getKey()]);
    Context::forget('user_tenant_ids');

    $data = Livewire::test(PayrollRunLines::class, ['payrollRunId' => $otherRun->getKey()])
        ->call('loadData')
        ->instance()
        ->getDataForTesting();

    expect(data_get($data, 'data'))->toBeEmpty();

    Livewire::test(PayrollRunView::class, ['id' => $otherRun->getKey()])
        ->assertNotFound();
});

test('recalculate, close and delete are refused without their permission', function (string $action, string $method): void {
    Permission::findOrCreate('action.' . $action::name(), 'web');
    $this->employee->update(['base_salary' => 3500]);

    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->call($method)
        ->assertNoRedirect();

    $this->payrollRun->refresh();

    expect($this->payrollRun->state)->toBe(PayrollRunStateEnum::Open)
        ->and((float) $this->payrollRun->lines()->sole()->amount)->toBe(3000.0);
})
    ->with([
        'recalculate' => [CalculatePayrollRun::class, 'recalculate'],
        'close' => [ClosePayrollRun::class, 'close'],
        'delete' => [DeletePayrollRun::class, 'delete'],
    ]);

test('export is refused without its permission', function (): void {
    app(PayrollTargetManager::class)
        ->register('livewire-test', LivewirePayrollRunTestTarget::class);
    ClosePayrollRun::make(['id' => $this->payrollRun->getKey()])->validate()->execute();
    Permission::findOrCreate('action.' . ExportPayrollRun::name(), 'web');

    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->call('export')
        ->assertReturned(false);

    $this->payrollRun->refresh();

    expect($this->payrollRun->getMedia('exports'))->toBeEmpty()
        ->and($this->payrollRun->exported_at)->toBeNull();
});

test('a closed run lists its frozen absences', function (): void {
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Vacation',
        'code' => 'V',
        'color' => '#0891b2',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
        'affects_vacation' => true,
        'percentage_deduction' => 1,
        'is_active' => true,
    ]);
    app(PayrollRunAbsence::class)->create([
        'payroll_run_id' => $this->payrollRun->getKey(),
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'date_from' => '2026-03-02',
        'date_to' => '2026-03-03',
        'days' => 2,
        'hours' => 16,
    ]);

    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->assertSet('absences.0.employee', 'Test Employee')
        ->assertSet('absences.0.absence_type', 'Vacation')
        ->assertSee('Vacation')
        ->assertSee(__(':from until :to, :days days, :hours hours', [
            'from' => Illuminate\Support\Carbon::parse('2026-03-02')
                ->locale(app()->getLocale())
                ->isoFormat('L'),
            'to' => Illuminate\Support\Carbon::parse('2026-03-03')
                ->locale(app()->getLocale())
                ->isoFormat('L'),
            'days' => '2.00',
            'hours' => '16.00',
        ]));
});

test('reopen makes a closed run editable again', function (): void {
    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->call('close')
        ->assertSee(__('Reopen payroll run'))
        ->call('reopen')
        ->assertHasNoErrors()
        ->assertReturned(true)
        ->assertSet('payrollRunForm.state', PayrollRunStateEnum::Open->value)
        ->assertSee(__('Recalculate'));
});

test('reopen is refused without its permission', function (): void {
    Permission::findOrCreate('action.' . ReopenPayrollRun::name(), 'web');
    ClosePayrollRun::make(['id' => $this->payrollRun->getKey()])->validate()->execute();

    Livewire::test(PayrollRunView::class, ['id' => $this->payrollRun->getKey()])
        ->call('reopen')
        ->assertReturned(false);

    expect($this->payrollRun->refresh()->state)->toBe(PayrollRunStateEnum::Closed);
});
