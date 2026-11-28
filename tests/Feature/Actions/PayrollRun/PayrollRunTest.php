<?php

use FluxErp\Actions\PayrollRun\CalculatePayrollRun;
use FluxErp\Actions\PayrollRun\ClosePayrollRun;
use FluxErp\Actions\PayrollRun\CreatePayrollRun;
use FluxErp\Actions\PayrollRun\DeletePayrollRun;
use FluxErp\Actions\PayrollRun\ExportPayrollRun;
use FluxErp\Contracts\PayrollTarget;
use FluxErp\Enums\PaymentIntervalEnum;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Enums\SalaryTypeEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\PayrollRun;
use FluxErp\Models\PayrollRunLine;
use FluxErp\Models\SalaryComponent;
use FluxErp\Models\Tenant;
use FluxErp\Models\WageType;
use FluxErp\Support\Payroll\PayrollTargetManager;
use Illuminate\Validation\ValidationException;

class FakePayrollTarget implements PayrollTarget
{
    public static function label(): string
    {
        return 'Fake';
    }

    public function export(PayrollRun $run): array
    {
        return [
            'master-data.txt' => $run->lines->pluck('employee.lastname')->unique()->implode(';'),
            'payroll-data.txt' => $run->lines
                ->map(fn (PayrollRunLine $line): string => $line->wage_type_code . '=' . $line->amount)
                ->implode(';'),
        ];
    }
}

function payrollEmployee(array $attributes = []): Employee
{
    return app(Employee::class)->create(array_merge([
        'tenant_id' => test()->dbTenant->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
        'employment_date' => '2020-01-01',
        'salary_type' => SalaryTypeEnum::Monthly,
        'base_salary' => 3000,
    ], $attributes));
}

function createPayrollRun(string $period = '2026-03-01'): PayrollRun
{
    return CreatePayrollRun::make([
        'tenant_id' => test()->dbTenant->getKey(),
        'period' => $period,
    ])
        ->validate()
        ->execute();
}

test('a run snapshots base salary and the components due in its month', function (): void {
    $wageType = app(WageType::class)->create(['name' => 'Bonus', 'code' => '1200']);
    $employee = payrollEmployee();

    app(SalaryComponent::class)->create([
        'employee_id' => $employee->getKey(),
        'wage_type_id' => $wageType->getKey(),
        'name' => 'Monthly bonus',
        'amount' => 100,
        'payment_interval' => PaymentIntervalEnum::Monthly,
    ]);
    app(SalaryComponent::class)->create([
        'employee_id' => $employee->getKey(),
        'name' => 'Christmas bonus',
        'amount' => 1200,
        'payment_interval' => PaymentIntervalEnum::Annual,
        'valid_from' => '2025-12-01',
    ]);
    app(SalaryComponent::class)->create([
        'employee_id' => $employee->getKey(),
        'name' => 'One off in March',
        'amount' => 500,
        'payment_interval' => PaymentIntervalEnum::Once,
        'valid_from' => '2026-03-15',
    ]);
    app(SalaryComponent::class)->create([
        'employee_id' => $employee->getKey(),
        'name' => 'Expired',
        'amount' => 999,
        'payment_interval' => PaymentIntervalEnum::Monthly,
        'valid_until' => '2026-02-28',
    ]);

    $run = createPayrollRun();

    expect($run->state)->toBe(PayrollRunStateEnum::Open)
        ->and($run->lines()->orderBy('id')->get()->map(fn (PayrollRunLine $line): array => [
            $line->label,
            $line->is_base_salary,
            $line->wage_type_code,
            (float) $line->amount,
        ])->all())
        ->toBe([
            ['Base salary', true, null, 3000.0],
            ['Monthly bonus', false, '1200', 100.0],
            ['One off in March', false, null, 500.0],
        ]);
});

test('quarterly and annual components are paid in the months of their cycle', function (): void {
    $employee = payrollEmployee(['base_salary' => null]);

    app(SalaryComponent::class)->create([
        'employee_id' => $employee->getKey(),
        'name' => 'Christmas bonus',
        'amount' => 1200,
        'payment_interval' => PaymentIntervalEnum::Annual,
        'valid_from' => '2025-12-01',
    ]);
    app(SalaryComponent::class)->create([
        'employee_id' => $employee->getKey(),
        'name' => 'Quarterly bonus',
        'amount' => 300,
        'payment_interval' => PaymentIntervalEnum::Quarterly,
        'valid_from' => '2026-01-10',
    ]);

    expect(createPayrollRun('2026-04-01')->lines()->pluck('label')->all())->toBe(['Quarterly bonus'])
        ->and(createPayrollRun('2026-05-01')->lines()->pluck('label')->all())->toBe([])
        ->and(createPayrollRun('2026-12-01')->lines()->pluck('label')->all())->toBe(['Christmas bonus']);
});

test('annual pay is split, hourly pay uses the worked hours of the month', function (): void {
    payrollEmployee(['lastname' => 'Annual', 'salary_type' => SalaryTypeEnum::Annual, 'base_salary' => 48000]);
    $hourly = payrollEmployee([
        'lastname' => 'Hourly',
        'salary_type' => SalaryTypeEnum::Hourly,
        'base_salary' => null,
        'hourly_rate' => 15,
    ]);

    foreach (['2026-02-27' => 8, '2026-03-02' => 8, '2026-03-03' => 4.5] as $date => $hours) {
        app(EmployeeDay::class)->create([
            'employee_id' => $hourly->getKey(),
            'date' => $date,
            'actual_hours' => $hours,
        ]);
    }

    $run = createPayrollRun();
    $lines = $run->lines()->with('employee')->get()->keyBy('employee.lastname');

    expect((float) $lines['Annual']->amount)->toBe(4000.0)
        ->and((float) $lines['Hourly']->quantity)->toBe(12.5)
        ->and((float) $lines['Hourly']->amount)->toBe(187.5);
});

test('employees outside the period or another tenant are not part of the run', function (): void {
    payrollEmployee(['lastname' => 'Left', 'termination_date' => '2026-02-28']);
    payrollEmployee(['lastname' => 'Future', 'employment_date' => '2026-04-01']);
    payrollEmployee(['lastname' => 'Stays']);
    payrollEmployee(['lastname' => 'Other tenant', 'tenant_id' => Tenant::factory()->create()->getKey()]);

    $run = createPayrollRun();

    expect($run->lines()->with('employee')->get()->pluck('employee.lastname')->all())->toBe(['Stays']);
});

test('the period is normalised to the first of the month and unique per tenant', function (): void {
    $run = createPayrollRun('2026-03-17');

    expect($run->period->toDateString())->toBe('2026-03-01');

    expect(fn () => createPayrollRun('2026-03-02'))->toThrow(ValidationException::class);
    expect(app(PayrollRun::class)->query()->count())->toBe(1);
});

test('a closed run is frozen', function (): void {
    $employee = payrollEmployee();
    $run = createPayrollRun();

    $run = ClosePayrollRun::make(['id' => $run->getKey()])->validate()->execute();

    expect($run->state)->toBe(PayrollRunStateEnum::Closed)
        ->and($run->closed_at)->not->toBeNull();

    $employee->update(['base_salary' => 9999]);

    expect(fn () => CalculatePayrollRun::make(['id' => $run->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class)
        ->and(fn () => DeletePayrollRun::make(['id' => $run->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class)
        ->and(fn () => ClosePayrollRun::make(['id' => $run->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class);

    expect((float) $run->lines()->sole()->amount)->toBe(3000.0);
    $this->assertDatabaseHas('payroll_runs', ['id' => $run->getKey()]);
});

test('an open run can be recalculated and deleted', function (): void {
    $employee = payrollEmployee();
    $run = createPayrollRun();

    $employee->update(['base_salary' => 3500]);
    CalculatePayrollRun::make(['id' => $run->getKey()])->validate()->execute();

    expect((float) $run->lines()->sole()->amount)->toBe(3500.0);

    DeletePayrollRun::make(['id' => $run->getKey()])->validate()->execute();

    $this->assertDatabaseMissing('payroll_runs', ['id' => $run->getKey()]);
    $this->assertDatabaseMissing('payroll_run_lines', ['payroll_run_id' => $run->getKey()]);
});

test('export hands the closed run to the chosen target and stores every file', function (): void {
    app(PayrollTargetManager::class)->register('fake', FakePayrollTarget::class);
    payrollEmployee(['lastname' => 'Doe']);
    $run = createPayrollRun();
    ClosePayrollRun::make(['id' => $run->getKey()])->validate()->execute();

    $media = ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'fake'])
        ->validate()
        ->execute();

    $run->refresh();

    expect($media->pluck('file_name')->all())->toBe(['master-data.txt', 'payroll-data.txt'])
        ->and(file_get_contents($media->first()->getPath()))->toBe('Doe')
        ->and(file_get_contents($media->last()->getPath()))->toBe('=3000.00')
        ->and($run->payroll_target)->toBe('fake')
        ->and($run->exported_at)->not->toBeNull()
        ->and($run->getMedia('exports'))->toHaveCount(2);
});

test('export refuses an open run and an unknown target', function (): void {
    app(PayrollTargetManager::class)->register('fake', FakePayrollTarget::class);
    payrollEmployee();
    $run = createPayrollRun();

    expect(fn () => ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'fake'])->validate()->execute())
        ->toThrow(ValidationException::class);

    ClosePayrollRun::make(['id' => $run->getKey()])->validate()->execute();

    expect(fn () => ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'missing'])->validate()->execute())
        ->toThrow(ValidationException::class);

    expect($run->refresh()->getMedia('exports'))->toBeEmpty()
        ->and($run->exported_at)->toBeNull();
});

test('the manager only accepts payroll targets', function (): void {
    expect(fn () => app(PayrollTargetManager::class)->register('wrong', stdClass::class))
        ->toThrow(InvalidArgumentException::class)
        ->and(app(PayrollTargetManager::class)->all())->not->toHaveKey('wrong');
});
