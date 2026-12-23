<?php

use FluxErp\Actions\Document\UploadDocument;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Livewire\HumanResources\Employees;
use FluxErp\Models\DocumentType;
use FluxErp\Models\Employee;
use FluxErp\Models\WorkTimeModel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Employees::class)
        ->assertOk();
});

test('edit with null resets form and opens modal', function (): void {
    Livewire::test(Employees::class)
        ->call('edit')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('employeeForm.id', null)
        ->assertSet('employeeForm.firstname', null)
        ->assertSet('employeeForm.lastname', null)
        ->assertOpensModal('employee-form-modal');
});

test('edit with id redirects to detail route', function (): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    Livewire::test(Employees::class)
        ->call('edit', $employee->getKey())
        ->assertRedirect();
});

test('can create employee via save', function (): void {
    $workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 24,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    $newUser = FluxErp\Models\User::factory()->create([
        'is_active' => true,
        'language_id' => $this->defaultLanguage->getKey(),
    ]);
    $newUser->tenants()->attach($this->dbTenant->getKey());

    Livewire::test(Employees::class)
        ->call('edit')
        ->set('employeeForm.firstname', 'New')
        ->set('employeeForm.lastname', 'Employee')
        ->set('employeeForm.tenant_id', $this->dbTenant->getKey())
        ->set('employeeForm.user_id', $newUser->getKey())
        ->set('employeeForm.employment_date', now()->format('Y-m-d'))
        ->set('employeeForm.work_time_model_id', $workTimeModel->getKey())
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $this->assertDatabaseHas('employees', [
        'firstname' => 'New',
        'lastname' => 'Employee',
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
});

test('save validates required fields', function (): void {
    Livewire::test(Employees::class)
        ->call('edit')
        ->set('employeeForm.firstname', null)
        ->set('employeeForm.lastname', null)
        ->call('save')
        ->assertReturned(false);
});

test('downloads the documents of the selected employees as zip', function (): void {
    Storage::fake('local');
    Queue::fake();

    $documentType = DocumentType::factory()->create([
        'name' => 'Contract',
        'model_types' => ['employee'],
        'is_active' => true,
    ]);

    $employees = collect(['Selected', 'Other'])
        ->map(function (string $lastname) use ($documentType): Employee {
            $employee = app(Employee::class)->create([
                'tenant_id' => $this->dbTenant->getKey(),
                'firstname' => 'Test',
                'lastname' => $lastname,
                'is_active' => true,
            ]);

            UploadDocument::make([
                'model_type' => morph_alias(Employee::class),
                'model_id' => $employee->getKey(),
                'document_type_id' => $documentType->getKey(),
                'document_date' => '2025-03-10',
                'media' => UploadedFile::fake()->createWithContent(
                    strtolower($lastname) . '.pdf',
                    "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n"
                ),
            ])
                ->validate()
                ->execute();

            return $employee;
        });

    $component = Livewire::test(Employees::class)
        ->set('selected', [$employees->first()->getKey()])
        ->call('downloadDocuments')
        ->assertFileDownloaded('documents.zip');

    $path = tempnam(sys_get_temp_dir(), 'documents');
    file_put_contents($path, base64_decode(data_get($component->effects, 'download.content')));

    $zip = new ZipArchive();
    $zip->open($path);
    $entries = collect(range(0, $zip->numFiles - 1))
        ->map(fn (int $index) => $zip->getNameIndex($index))
        ->all();
    $zip->close();
    unlink($path);

    expect($entries)->toBe(['Test Selected/2025/Contract/selected.pdf']);
});

test('export payroll records streams a zip for the period', function (): void {
    Storage::fake('local');
    Queue::fake();
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'employee_number' => 'P-17',
        'firstname' => 'Anna',
        'lastname' => 'Muster',
        'is_active' => true,
    ]);
    $contract = DocumentType::factory()->create([
        'name' => 'Contract',
        'model_types' => ['employee'],
        'is_payroll_record' => true,
    ]);
    foreach (
        ['inside.pdf' => '2025-03-10', 'outside.pdf' => '2024-12-31'] as $fileName => $documentDate
    ) {
        UploadDocument::make([
            'model_type' => morph_alias(Employee::class),
            'model_id' => $employee->getKey(),
            'document_type_id' => $contract->getKey(),
            'document_date' => $documentDate,
            'media' => UploadedFile::fake()->createWithContent($fileName, "%PDF-1.4\n%%EOF\n"),
        ])
            ->validate()
            ->execute();
    }

    $component = Livewire::test(Employees::class)
        ->set('payrollRecordsPeriod', ['2025-01-01', '2025-12-31'])
        ->call('exportPayrollRecords')
        ->assertHasNoErrors()
        ->assertFileDownloaded('payroll-records.zip');

    $path = tempnam(sys_get_temp_dir(), 'payroll');
    file_put_contents($path, base64_decode(data_get($component->effects, 'download.content')));
    $zip = new ZipArchive();
    $zip->open($path);

    expect($zip->locateName('2025/Contract/P-17/inside.pdf'))->not->toBeFalse()
        ->and($zip->numFiles)->toBe(2);
});

test('export payroll records refuses a period without an end', function (): void {
    Livewire::test(Employees::class)
        ->set('payrollRecordsPeriod', ['2025-01-01'])
        ->call('exportPayrollRecords')
        ->assertNoFileDownloaded();
});

test('save creates employee with lastname only', function (): void {
    Livewire::test(Employees::class)
        ->call('edit')
        ->set('employeeForm.lastname', 'Lastname Only')
        ->set('employeeForm.tenant_id', $this->dbTenant->getKey())
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $employee = Employee::query()
        ->where('lastname', 'Lastname Only')
        ->sole();

    expect($employee)
        ->firstname->toBeNull()
        ->employment_date->toBeNull()
        ->and($employee->getWorkTimeModel())->toBeNull();
});
