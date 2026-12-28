<?php

use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Actions\PayrollRun\CalculatePayrollRun;
use FluxErp\Actions\PayrollRun\ClosePayrollRun;
use FluxErp\Actions\PayrollRun\CreatePayrollRun;
use FluxErp\Actions\PayrollRun\DeletePayrollRun;
use FluxErp\Actions\PayrollRun\ExportPayrollRun;
use FluxErp\Actions\PayrollRun\ReopenPayrollRun;
use FluxErp\Contracts\PayrollTarget;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Enums\PaymentIntervalEnum;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Enums\SalaryTypeEnum;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\Media;
use FluxErp\Models\PayrollRun;
use FluxErp\Models\PayrollRunAbsence;
use FluxErp\Models\PayrollRunLine;
use FluxErp\Models\Permission;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\SalaryComponent;
use FluxErp\Models\Tenant;
use FluxErp\Models\Token;
use FluxErp\Models\WageType;
use FluxErp\Models\WorkTimeModel;
use FluxErp\Support\Payroll\PayrollTargetManager;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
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
                ->map(
                    fn (PayrollRunLine $line): string => $line->wage_type_code . '=' . $line->amount
                )
                ->implode(';'),
        ];
    }
}

class BytePayrollTarget implements PayrollTarget
{
    public static function label(): string
    {
        return 'Bytes';
    }

    public function export(PayrollRun $run): array
    {
        return [
            'bom.csv' => "\xEF\xBB\xBF 1;2\r\n",
            'empty.txt' => '',
        ];
    }
}

class FailingPayrollTarget implements PayrollTarget
{
    public static function label(): string
    {
        return 'Failing';
    }

    public function export(PayrollRun $run): array
    {
        throw new RuntimeException('Target broke');
    }
}

class RefusingPayrollTarget implements PayrollTarget
{
    public static function label(): string
    {
        return 'Refusing';
    }

    public function export(PayrollRun $run): array
    {
        throw ValidationException::withMessages(['payroll_target' => ['Personnel number missing']]);
    }
}

beforeEach(function (): void {
    app(WageType::class)->create(['name' => 'Salary', 'code' => '2000', 'is_base_salary' => true]);
    app(WageType::class)->create([
        'name' => 'Hourly wage',
        'code' => '2100',
        'is_hourly_wage' => true,
    ]);
});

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
            ['Base salary', true, '2000', 3000.0],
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

    expect(
        createPayrollRun('2026-04-01')
            ->lines()
            ->pluck('label')
            ->all()
    )
        ->toBe(['Quarterly bonus'])
        ->and(
            createPayrollRun('2026-05-01')
                ->lines()
                ->pluck('label')
                ->all()
        )
        ->toBe([])
        ->and(
            createPayrollRun('2026-12-01')
                ->lines()
                ->pluck('label')
                ->all()
        )
        ->toBe(['Christmas bonus']);
});

test('annual pay is split, hourly pay uses the worked hours of the month', function (): void {
    payrollEmployee([
        'lastname' => 'Annual',
        'salary_type' => SalaryTypeEnum::Annual,
        'base_salary' => 48000,
    ]);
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
    $otherTenant = Tenant::factory()->create();
    payrollEmployee(['lastname' => 'Other tenant', 'tenant_id' => $otherTenant->getKey()]);

    $this->user->tenants()->sync([$this->dbTenant->getKey(), $otherTenant->getKey()]);
    Context::forget('user_tenant_ids');

    $run = createPayrollRun();

    expect(
        $run->lines()
            ->with('employee')
            ->get()
            ->pluck('employee.lastname')
            ->all()
    )
        ->toBe(['Stays']);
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
        ->and(file_get_contents($media->last()->getPath()))->toBe('2000=3000.00')
        ->and($run->payroll_target)->toBe('fake')
        ->and($run->exported_at)->not->toBeNull()
        ->and($run->getMedia('exports'))->toHaveCount(2);
});

test('export refuses an open run and an unknown target', function (): void {
    app(PayrollTargetManager::class)->register('fake', FakePayrollTarget::class);
    payrollEmployee();
    $run = createPayrollRun();

    expect(fn () => ExportPayrollRun::make([
        'id' => $run->getKey(),
        'payroll_target' => 'fake',
    ])
        ->validate()
        ->execute()
    )
        ->toThrow(ValidationException::class);

    ClosePayrollRun::make(['id' => $run->getKey()])->validate()->execute();

    expect(fn () => ExportPayrollRun::make([
        'id' => $run->getKey(),
        'payroll_target' => 'missing',
    ])
        ->validate()
        ->execute()
    )
        ->toThrow(ValidationException::class);

    expect($run->refresh()->getMedia('exports'))->toBeEmpty()
        ->and($run->exported_at)->toBeNull();
});

test('the manager only accepts payroll targets', function (): void {
    expect(fn () => app(PayrollTargetManager::class)->register('wrong', stdClass::class))
        ->toThrow(InvalidArgumentException::class)
        ->and(app(PayrollTargetManager::class)->all())->not->toHaveKey('wrong');
});

function absenceEmployee(): Employee
{
    $workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'has_fixed_hours' => true,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    $employee = payrollEmployee(['user_id' => test()->user->getKey()]);

    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $employee->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
        'valid_from' => '2025-01-01',
        'valid_until' => null,
        'annual_vacation_days' => 30,
    ]);

    return $employee->fresh('workTimeModelHistory.workTimeModel');
}

function absenceType(string $percentageDeduction = '1.00'): AbsenceType
{
    return app(AbsenceType::class)->create([
        'name' => 'Absence ' . $percentageDeduction,
        'code' => 'A' . str_replace('.', '', $percentageDeduction),
        'color' => '#0891b2',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
        'affects_vacation' => true,
        'percentage_deduction' => $percentageDeduction,
        'is_active' => true,
    ]);
}

function absenceRequest(
    Employee $employee,
    AbsenceType $absenceType,
    string $from,
    string $to,
    AbsenceRequestStateEnum $state
): AbsenceRequest {
    return app(AbsenceRequest::class)->create([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $from,
        'end_date' => $to,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => $state,
    ]);
}

function closePayrollRun(PayrollRun $run): PayrollRun
{
    return ClosePayrollRun::make(['id' => $run->getKey()])->validate()->execute();
}

test('a user of one tenant can not reach the run of another tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    $run = CreatePayrollRun::make(['tenant_id' => $otherTenant->getKey(), 'period' => '2026-03-01'])
        ->validate()
        ->execute();

    $this->user->tenants()->sync([$this->dbTenant->getKey()]);
    Context::forget('user_tenant_ids');

    expect(app(PayrollRun::class)->query()->whereKey($run->getKey())->exists())->toBeFalse()
        ->and(fn () => CalculatePayrollRun::make(['id' => $run->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class);
});

test('export files are stored read only on the local disk', function (): void {
    app(PayrollTargetManager::class)->register('fake', FakePayrollTarget::class);
    payrollEmployee();
    $run = closePayrollRun(createPayrollRun());

    $media = ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'fake'])
        ->validate()
        ->execute();

    expect($media->pluck('disk')->unique()->all())->toBe(['local'])
        ->and(fn () => UploadMedia::make([
            'model_type' => $run->getMorphClass(),
            'model_id' => $run->getKey(),
            'collection_name' => 'exports',
            'media' => 'forged',
            'media_type' => 'string',
            'file_name' => 'forged.txt',
        ])->validate()->execute())
        ->toThrow(ValidationException::class);

    expect($run->refresh()->getMedia('exports'))->toHaveCount(2);
});

test('export files can only be fetched by users who may see payroll runs', function (): void {
    app(PayrollTargetManager::class)->register('fake', FakePayrollTarget::class);
    payrollEmployee();
    $run = closePayrollRun(createPayrollRun());

    $media = ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'fake'])
        ->validate()
        ->execute()
        ->first();

    $permission = Permission::findOrCreate(
        route_to_permission('human-resources.payroll-runs.show', false),
        'web'
    );

    $this->actingAs($this->user, 'web')
        ->get('/media/' . $media->getKey())
        ->assertNotFound();

    $this->user->givePermissionTo($permission);

    $this->actingAs($this->user->fresh(), 'web')
        ->get('/media/' . $media->getKey())
        ->assertOk();
});

test('a run closed after validation is neither recalculated, deleted nor closed again', function (): void {
    $employee = payrollEmployee();
    $run = createPayrollRun();

    $calculate = CalculatePayrollRun::make(['id' => $run->getKey()])->validate();
    $delete = DeletePayrollRun::make(['id' => $run->getKey()])->validate();
    $close = ClosePayrollRun::make(['id' => $run->getKey()])->validate();

    $run->update(['state' => PayrollRunStateEnum::Closed, 'closed_at' => '2026-04-01 10:00:00']);
    $employee->update(['base_salary' => 9999]);

    expect(fn () => $calculate->execute())->toThrow(ValidationException::class)
        ->and(fn () => $delete->execute())->toThrow(ValidationException::class)
        ->and(fn () => $close->execute())->toThrow(ValidationException::class);

    expect((float) $run->lines()->sole()->amount)->toBe(3000.0)
        ->and($run->refresh()->closed_at->toDateTimeString())->toBe('2026-04-01 10:00:00');
    $this->assertDatabaseHas('payroll_runs', ['id' => $run->getKey()]);
});

test('a line of a closed run keeps its soft deleted employee', function (): void {
    $employee = payrollEmployee();
    $run = closePayrollRun(createPayrollRun());

    $employee->delete();

    expect($run->lines()->sole()->employee?->getKey())->toBe($employee->getKey());
});

test('an employee leaving within the month is part of the run even when inactive', function (): void {
    $employee = payrollEmployee(['termination_date' => '2026-03-15', 'is_active' => false]);

    $line = createPayrollRun()->lines()->sole();

    expect($line->employee_id)->toBe($employee->getKey())
        ->and($line->is_base_salary)->toBeTrue();
});

test('an invalid period is a validation error', function (mixed $period): void {
    CreatePayrollRun::make(['tenant_id' => $this->dbTenant->getKey(), 'period' => $period])
        ->validate()
        ->execute();
})
    ->with(['string' => ['foo'], 'array' => [['2026-03-01']]])
    ->throws(ValidationException::class);

test('amounts are rounded half up to cents', function (): void {
    payrollEmployee([
        'lastname' => 'Annual',
        'salary_type' => SalaryTypeEnum::Annual,
        'base_salary' => 50000,
    ]);
    $hourly = payrollEmployee([
        'lastname' => 'Hourly',
        'salary_type' => SalaryTypeEnum::Hourly,
        'base_salary' => null,
        'hourly_rate' => 13.33,
    ]);
    app(EmployeeDay::class)->create([
        'employee_id' => $hourly->getKey(),
        'date' => '2026-03-02',
        'actual_hours' => 7.25,
    ]);

    $lines = createPayrollRun()->lines()->with('employee')->get()->keyBy('employee.lastname');

    expect($lines['Annual']->amount)->toBe('4166.67')
        ->and($lines['Hourly']->quantity)->toBe('7.25')
        ->and($lines['Hourly']->amount)->toBe('96.64');
});

test('worked hours of all hourly employees are summed in one query', function (): void {
    foreach (['A', 'B', 'C'] as $lastname) {
        $employee = payrollEmployee([
            'lastname' => $lastname,
            'salary_type' => SalaryTypeEnum::Hourly,
            'base_salary' => null,
            'hourly_rate' => 10,
        ]);
        app(EmployeeDay::class)->create([
            'employee_id' => $employee->getKey(),
            'date' => '2026-03-02',
            'actual_hours' => 8,
        ]);
    }

    DB::enableQueryLog();
    $run = createPayrollRun();
    $queries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], 'employee_days'));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($run->lines()->pluck('amount')->all())->toBe(['80.00', '80.00', '80.00']);
});

test('a one off component is only paid in its month', function (): void {
    $employee = payrollEmployee(['base_salary' => null]);
    app(SalaryComponent::class)->create([
        'employee_id' => $employee->getKey(),
        'name' => 'One off in March',
        'amount' => 500,
        'payment_interval' => PaymentIntervalEnum::Once,
        'valid_from' => '2026-03-15',
    ]);

    expect(
        createPayrollRun('2026-03-01')
            ->lines()
            ->pluck('label')
            ->all()
    )
        ->toBe(['One off in March'])
        ->and(
            createPayrollRun('2026-04-01')
                ->lines()
                ->pluck('label')
                ->all()
        )
        ->toBe([]);
});

test('closing a run freezes the approved absences of its month', function (): void {
    $employee = absenceEmployee();
    $vacation = absenceType();
    $unpaid = absenceType('0.00');

    $spanning = absenceRequest(
        $employee,
        $vacation,
        '2026-02-23',
        '2026-03-06',
        AbsenceRequestStateEnum::Approved
    );
    $withoutDeduction = absenceRequest(
        $employee,
        $unpaid,
        '2026-03-16',
        '2026-03-17',
        AbsenceRequestStateEnum::Approved
    );
    absenceRequest(
        $employee,
        $vacation,
        '2026-03-09',
        '2026-03-09',
        AbsenceRequestStateEnum::Pending
    );
    absenceRequest(
        $employee,
        $vacation,
        '2026-03-10',
        '2026-03-10',
        AbsenceRequestStateEnum::Rejected
    );
    absenceRequest(
        $employee,
        $vacation,
        '2026-03-07',
        '2026-03-08',
        AbsenceRequestStateEnum::Approved
    );
    absenceRequest(
        $employee,
        $vacation,
        '2026-04-01',
        '2026-04-02',
        AbsenceRequestStateEnum::Approved
    );

    $run = closePayrollRun(createPayrollRun());

    expect(
        $run->absences()
            ->orderBy('date_from')
            ->get()
            ->map(fn (PayrollRunAbsence $absence): array => [
                $absence->employee_id,
                $absence->absence_request_id,
                $absence->absence_type_id,
                $absence->date_from->toDateString(),
                $absence->date_to->toDateString(),
                $absence->days,
                $absence->hours,
            ])
            ->all()
    )
        ->toBe([
            [
                $employee->getKey(),
                $spanning->getKey(),
                $vacation->getKey(),
                '2026-03-01',
                '2026-03-06',
                '5.00',
                '40.00',
            ],
            [
                $employee->getKey(),
                $withoutDeduction->getKey(),
                $unpaid->getKey(),
                '2026-03-16',
                '2026-03-17',
                '2.00',
                '16.00',
            ],
        ]);
});

test('an absence approved after closing is not part of the frozen run', function (): void {
    $employee = absenceEmployee();
    $absenceRequest = absenceRequest(
        $employee,
        absenceType(),
        '2026-03-02',
        '2026-03-03',
        AbsenceRequestStateEnum::Pending
    );

    $run = closePayrollRun(createPayrollRun());

    $absenceRequest->update(['state' => AbsenceRequestStateEnum::Approved]);

    expect($run->absences()->count())->toBe(0)
        ->and($run->lines()->count())->toBe(1);
});

test('closing is refused while an absent employee has no work time model', function (): void {
    $employee = payrollEmployee(['firstname' => 'Max', 'lastname' => 'Modellos']);
    absenceRequest(
        $employee,
        absenceType(),
        '2026-03-02',
        '2026-03-03',
        AbsenceRequestStateEnum::Approved
    );
    $run = createPayrollRun();

    expect(fn () => closePayrollRun($run))
        ->toThrow(ValidationException::class, 'Max Modellos');

    expect($run->refresh()->state)->toBe(PayrollRunStateEnum::Open)
        ->and($run->absences()->count())->toBe(0);
});

test('export files stay hidden from tokens and addresses', function (): void {
    app(PayrollTargetManager::class)->register('fake', FakePayrollTarget::class);
    payrollEmployee();
    $run = closePayrollRun(createPayrollRun());
    $mediaIds = ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'fake'])
        ->validate()
        ->execute()
        ->pluck('id');
    $address = Address::factory()->create(['contact_id' => Contact::factory()->create()->getKey()]);

    $this->actingAs(Token::query()->create(['name' => 'integration']), 'web');

    expect(resolve_static(Media::class, 'query')->whereKey($mediaIds)->exists())->toBeFalse();

    $this->actingAs($address, 'web');

    expect(resolve_static(Media::class, 'query')->whereKey($mediaIds)->exists())->toBeFalse();
});

test('export files of another tenant stay hidden from users who may see payroll runs', function (): void {
    app(PayrollTargetManager::class)->register('fake', FakePayrollTarget::class);
    $otherTenant = Tenant::factory()->create();
    payrollEmployee(['tenant_id' => $otherTenant->getKey()]);
    $run = closePayrollRun(
        CreatePayrollRun::make(['tenant_id' => $otherTenant->getKey(), 'period' => '2026-03-01'])
            ->validate()
            ->execute()
    );
    $mediaIds = ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'fake'])
        ->validate()
        ->execute()
        ->pluck('id');

    $this->user->givePermissionTo(
        Permission::findOrCreate(
            route_to_permission('human-resources.payroll-runs.show', false),
            'web'
        )
    );
    $this->user->tenants()->sync([$this->dbTenant->getKey()]);
    Context::forget('user_tenant_ids');
    $this->actingAs($this->user->fresh(), 'web');

    expect(resolve_static(Media::class, 'query')->whereKey($mediaIds)->exists())->toBeFalse();
});

test('export stores the files of the target byte for byte', function (): void {
    app(PayrollTargetManager::class)->register('bytes', BytePayrollTarget::class);
    payrollEmployee();
    $run = closePayrollRun(createPayrollRun());

    $media = ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'bytes'])
        ->validate()
        ->execute();

    expect(file_get_contents($media->first()->getPath()))->toBe("\xEF\xBB\xBF 1;2\r\n")
        ->and(file_get_contents($media->last()->getPath()))->toBe('');
});

test('base salary lines carry the wage type marked for their salary type', function (): void {
    $baseSalary = app(WageType::class)->create([
        'name' => 'Salary',
        'code' => '2000',
        'is_base_salary' => true,
    ]);
    $hourlyWage = app(WageType::class)->create([
        'name' => 'Hourly wage',
        'code' => '2100',
        'is_hourly_wage' => true,
    ]);
    payrollEmployee(['lastname' => 'Monthly']);
    payrollEmployee([
        'lastname' => 'Annual',
        'salary_type' => SalaryTypeEnum::Annual,
        'base_salary' => 48000,
    ]);
    payrollEmployee([
        'lastname' => 'Hourly',
        'salary_type' => SalaryTypeEnum::Hourly,
        'base_salary' => null,
        'hourly_rate' => 15,
    ]);

    $lines = createPayrollRun()->lines()->with('employee')->get()->keyBy('employee.lastname');

    expect(
        $lines->map(
            fn (PayrollRunLine $line): array => [$line->wage_type_id, $line->wage_type_code]
        )
            ->all()
    )
        ->toBe([
            'Monthly' => [$baseSalary->getKey(), '2000'],
            'Annual' => [$baseSalary->getKey(), '2000'],
            'Hourly' => [$hourlyWage->getKey(), '2100'],
        ]);
});

test('closing a run recalculates its lines first', function (): void {
    $employee = payrollEmployee();
    $run = createPayrollRun();

    $employee->update(['base_salary' => 3500]);

    expect((float) closePayrollRun($run)->lines()->sole()->amount)->toBe(3500.0);
});

test('joining, leaving and components starting within the month are not prorated', function (): void {
    $employee = payrollEmployee([
        'employment_date' => '2026-03-16',
        'termination_date' => '2026-03-20',
    ]);
    app(SalaryComponent::class)->create([
        'employee_id' => $employee->getKey(),
        'name' => 'Bonus from the middle of the month',
        'amount' => 100,
        'payment_interval' => PaymentIntervalEnum::Monthly,
        'valid_from' => '2026-03-16',
    ]);

    expect(
        createPayrollRun()
            ->lines()
            ->orderBy('id')
            ->pluck('amount')
            ->all()
    )
        ->toBe(['3000.00', '100.00']);
});

test('a run created for the same period in parallel is a validation error', function (): void {
    $action = CreatePayrollRun::make([
        'tenant_id' => $this->dbTenant->getKey(),
        'period' => '2026-03-01',
    ])->validate();
    createPayrollRun();

    expect(fn () => $action->execute())->toThrow(ValidationException::class);
});

test('a failing target is reported and turned into a validation error', function (): void {
    app(PayrollTargetManager::class)->register('failing', FailingPayrollTarget::class);
    app(PayrollTargetManager::class)->register('refusing', RefusingPayrollTarget::class);
    payrollEmployee();
    $run = closePayrollRun(createPayrollRun());
    $reported = [];
    app(Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(
        function (RuntimeException $e) use (&$reported): bool {
            $reported[] = $e->getMessage();

            return false;
        }
    );

    expect(fn () => ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'failing'])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class)
        ->and($reported)->toBe(['Target broke'])
        ->and(fn () => ExportPayrollRun::make([
            'id' => $run->getKey(),
            'payroll_target' => 'refusing',
        ])
            ->validate()
            ->execute()
        )->toThrow(ValidationException::class, 'Personnel number missing');

    expect($run->refresh()->getMedia('exports'))->toBeEmpty()
        ->and($run->exported_at)->toBeNull();
});

test('a line keeps its soft deleted wage type', function (): void {
    $wageType = app(WageType::class)->create([
        'name' => 'Salary',
        'code' => '2000',
        'is_base_salary' => true,
    ]);
    payrollEmployee();
    $run = createPayrollRun();

    $wageType->delete();

    expect($run->lines()->sole()->wageType?->getKey())->toBe($wageType->getKey());
});

test('closing is refused while no active wage type holds the base salary of a line', function (string $salaryType, string $flag): void {
    payrollEmployee([
        'salary_type' => $salaryType,
        'base_salary' => $salaryType === SalaryTypeEnum::Hourly->value ? null : 3000,
        'hourly_rate' => $salaryType === SalaryTypeEnum::Hourly->value ? 15 : null,
    ]);
    WageType::query()->where($flag, true)->update(['is_active' => false]);
    $run = createPayrollRun();

    expect(fn () => closePayrollRun($run))->toThrow(ValidationException::class);
    expect($run->refresh()->state)->toBe(PayrollRunStateEnum::Open);
})
    ->with([
        'monthly' => [SalaryTypeEnum::Monthly->value, 'is_base_salary'],
        'hourly' => [SalaryTypeEnum::Hourly->value, 'is_hourly_wage'],
    ]);

test('a run without base salary lines closes without a marked wage type', function (): void {
    WageType::query()->update(['is_base_salary' => false, 'is_hourly_wage' => false]);
    $employee = payrollEmployee(['base_salary' => null]);
    app(SalaryComponent::class)->create([
        'employee_id' => $employee->getKey(),
        'name' => 'Bonus',
        'amount' => 100,
        'payment_interval' => PaymentIntervalEnum::Monthly,
    ]);

    expect(closePayrollRun(createPayrollRun())->state)->toBe(PayrollRunStateEnum::Closed);
});

test('a closed run can be reopened, corrected and closed again until it is exported', function (): void {
    $employee = absenceEmployee();
    $absenceRequest = absenceRequest(
        $employee,
        absenceType(),
        '2026-03-02',
        '2026-03-03',
        AbsenceRequestStateEnum::Approved
    );
    $run = closePayrollRun(createPayrollRun());

    $run = ReopenPayrollRun::make(['id' => $run->getKey()])->validate()->execute();

    expect($run->state)->toBe(PayrollRunStateEnum::Open)
        ->and($run->closed_at)->toBeNull()
        ->and($run->closed_by_id)->toBeNull()
        ->and($run->absences()->count())->toBe(0);

    $employee->update(['base_salary' => 3500]);
    $run = closePayrollRun($run);

    expect($run->state)->toBe(PayrollRunStateEnum::Closed)
        ->and((float) $run->lines()->sole()->amount)->toBe(3500.0)
        ->and($run->absences()->sole()->absence_request_id)->toBe($absenceRequest->getKey());

    $run->update(['exported_at' => now()]);

    expect(fn () => ReopenPayrollRun::make(['id' => $run->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class)
        ->and($run->refresh()->state)->toBe(PayrollRunStateEnum::Closed);
});

test('an open run can not be reopened', function (): void {
    payrollEmployee();
    $run = createPayrollRun();

    expect(fn () => ReopenPayrollRun::make(['id' => $run->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class);
});

test('a run reopened after validation is not exported', function (): void {
    payrollEmployee();
    app(PayrollTargetManager::class)->register('fake', FakePayrollTarget::class);
    $run = closePayrollRun(createPayrollRun());

    $export = ExportPayrollRun::make(['id' => $run->getKey(), 'payroll_target' => 'fake'])->validate();
    ReopenPayrollRun::make(['id' => $run->getKey()])->validate()->execute();

    expect(fn () => $export->execute())->toThrow(ValidationException::class)
        ->and($run->refresh()->exported_at)->toBeNull()
        ->and($run->getMedia('exports'))->toBeEmpty();
});
