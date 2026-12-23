<?php

use FluxErp\Actions\Document\UploadDocument;
use FluxErp\Enums\DocumentReviewStateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Enums\SalaryTypeEnum;
use FluxErp\Livewire\HumanResources\Dashboard;
use FluxErp\Models\DocumentType;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDepartment;
use FluxErp\Models\Media;
use FluxErp\Models\Permission;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTimeModel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->createEmployee = fn (array $attributes = []): Employee => app(Employee::class)->create(
        array_merge(
            [
                'tenant_id' => $this->dbTenant->getKey(),
                'firstname' => 'Test',
                'lastname' => 'Employee',
                'is_active' => true,
                'employment_date' => now()->subYear(),
                'salary_type' => SalaryTypeEnum::Monthly,
                'base_salary' => 2000,
                'employer_contribution_rate' => 10,
            ],
            $attributes
        )
    );

    $this->addPersonnelCostsWidgets = function (): void {
        foreach ([
            'personnel-costs-box',
            'personnel-costs-by-department-chart',
            'personnel-costs-per-employee-widget',
        ] as $index => $name) {
            $this->user
                ->widgets()
                ->create([
                    'component_name' => 'widgets.human-resources.' . $name,
                    'dashboard_component' => Dashboard::class,
                    'width' => 2,
                    'height' => 2,
                    'order_column' => $index * 2,
                ]);
        }
    };

    $this->widget = fn (string $name): string => '[wire\\:name="widgets.human-resources.' . $name . '"]';
});

test('hr dashboard loads without js errors', function (): void {
    visit(route('human-resources.dashboard'))
        ->assertNoSmoke();
});

test('employees list loads without js errors', function (): void {
    visit(route('human-resources.employees'))
        ->assertNoSmoke();
});

test('employees list shows data table', function (): void {
    visit(route('human-resources.employees'))
        ->assertNoSmoke()
        ->assertPresent('[tall-datatable]');
});

test('bulk closing employee days without a time frame reports the missing time frame', function (): void {
    $page = visit(route('human-resources.employees'))
        ->assertNoSmoke();

    $result = $page->script(<<<'JS'
        async () => {
            const wire = Livewire.all()
                .find((component) => component.name === 'human-resources.employees')
                .$wire;

            return {
                closed: await wire.closeEmployeeDay(),
                timeframeError: wire.$errors.has('timeframe'),
            };
        }
    JS);

    expect($result)->toBe(['closed' => false, 'timeframeError' => true]);
});

test('work times page loads without js errors', function (): void {
    visit(route('human-resources.work-times'))
        ->assertNoSmoke();
});

test('work times shows data table', function (): void {
    visit(route('human-resources.work-times'))
        ->assertNoSmoke()
        ->assertPresent('[tall-datatable]');
});

test('absence requests page loads without js errors', function (): void {
    visit(route('human-resources.absence-requests'))
        ->assertNoSmoke();
});

test('absence requests shows data table', function (): void {
    visit(route('human-resources.absence-requests'))
        ->assertNoSmoke()
        ->assertPresent('[tall-datatable]');
});

test('attendance overview page loads without js errors', function (): void {
    visit(route('human-resources.attendance-overview'))
        ->assertNoSmoke();
});

test('employee days page loads without js errors', function (): void {
    visit(route('human-resources.employee-days'))
        ->assertNoSmoke();
});

test('employee days shows data table', function (): void {
    visit(route('human-resources.employee-days'))
        ->assertNoSmoke()
        ->assertPresent('[tall-datatable]');
});

test('salary tab saves the typed salary and component and updates the costs', function (): void {
    $employee = ($this->createEmployee)();

    $page = visit(route('human-resources.employees.id', [
        'id' => $employee->getKey(),
        'tab' => 'employee.salary',
    ]))
        ->assertNoSmoke()
        ->assertSeeIn('[x-text="$wire.costs.total"]', Number::currency(2200));

    $page->type('input[wire\\:model="employeeSalaryForm.base_salary"]', '2500')
        ->click('button[wire\\:click="saveSalary()"]')
        ->assertSeeIn('[x-text="$wire.costs.total"]', Number::currency(2750));

    $page->click('button[x-on\\:click="$wire.edit()"]')
        ->assertVisible('#salary-component-form-modal input[wire\\:model="salaryComponentForm.name"]')
        ->type('#salary-component-form-modal input[wire\\:model="salaryComponentForm.name"]', 'Allowance')
        ->type('#salary-component-form-modal input[wire\\:model="salaryComponentForm.amount"]', '100')
        ->click($this->tsSelect('salaryComponentForm.payment_interval'))
        ->click($this->tsSelectOption('Monthly'))
        ->click('#salary-component-form-modal button[x-on\\:click*="$wire.save()"]')
        ->assertSeeIn('[x-text="$wire.costs.gross"]', Number::currency(2600))
        ->assertSee('Allowance')
        ->assertNoJavaScriptErrors();

    expect(bccomp($employee->refresh()->base_salary, '2500', 2))->toBe(0)
        ->and($employee->salaryComponents()->where('name', 'Allowance')->exists())->toBeTrue();
});

test('personnel file takes an employee upload for review and locks it after approval', function (): void {
    Storage::fake('local');
    Queue::fake();

    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    $settings = visit(route('settings.document-types'))->assertNoSmoke();
    $settings->script(<<<'JS'
        () => Livewire.all().find((c) => c.name === 'settings.document-types').$wire.edit()
    JS);
    waitForCondition($settings, <<<'JS'
        () => document.querySelector('#edit-document-type-modal')?.offsetParent !== null
    JS, 10000);
    $settings->script(<<<'JS'
        () => {
            const wire = Livewire.all().find((c) => c.name === 'settings.document-types').$wire;
            wire.documentTypeForm.name = 'Certificate';
            wire.documentTypeForm.model_types = ['employee'];
            wire.documentTypeForm.retention_years = 6;
            wire.documentTypeForm.is_owner_uploadable = true;
            document.querySelector('#edit-document-type-modal [x-on\\:click*="$wire.save()"]').click();
        }
    JS);
    waitForCondition($settings, <<<'JS'
        () => document.querySelector('#edit-document-type-modal')?.offsetParent === null
    JS, 10000);

    $documentType = DocumentType::query()->where('name', 'Certificate')->sole();

    Permission::findOrCreate('action.document.review', 'web');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    UploadDocument::make([
        'model_type' => morph_alias(Employee::class),
        'model_id' => $employee->getKey(),
        'document_type_id' => $documentType->getKey(),
        'document_date' => '2025-03-10',
        'media' => UploadedFile::fake()->createWithContent('certificate.pdf', "%PDF-1.4\n%%EOF\n"),
    ])
        ->validate()
        ->execute();

    $profile = visit(route(
        'human-resources.my-employee-profile',
        ['tab' => 'my-employee-profile.documents']
    ))
        ->assertNoSmoke();
    waitForDataTable($profile);
    $profile->assertSee('certificate.pdf')
        ->assertNoJavascriptErrors();

    $document = Media::query()->withoutGlobalScopes()->whereNotNull('document_type_id')->sole();
    expect($document->review_state)->toBe(DocumentReviewStateEnum::Pending);

    $this->user->givePermissionTo('action.document.review');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $file = visit(route('human-resources.employees.id', [
        'id' => $employee->getKey(),
        'tab' => 'employee.documents',
    ]))
        ->assertNoSmoke();
    waitForDataTable($file);
    $file->script(<<<JS
        () => Livewire.all().find((c) => c.name === 'employee.documents').\$wire.review({$document->getKey()})
    JS);
    waitForCondition($file, <<<'JS'
        () => document.querySelector('#review-document-modal')?.offsetParent !== null
    JS, 10000);
    $file->script(<<<'JS'
        () => document.querySelector('#review-document-modal [x-on\\:click*="saveReview(\'approved\')"]').click()
    JS);
    waitForCondition($file, <<<'JS'
        () => document.querySelector('#review-document-modal')?.offsetParent === null
    JS, 10000);

    expect($document->refresh()->review_state)->toBe(DocumentReviewStateEnum::Approved)
        ->and($document->retain_until->toDateString())->toBe('2031-12-31');

    waitForCondition($file, <<<'JS'
        () => {
            const buttons = [...document.querySelectorAll('[wire\\:click^="deleteDocument"]')];

            return buttons.length > 0 && buttons.every((button) => button.offsetParent === null);
        }
    JS, 10000);

    $file->assertNoJavascriptErrors();
});

test('salary tab is hidden from a user without its tab permission', function (): void {
    Permission::findOrCreate('tab.employee.salary', 'web');

    $employee = ($this->createEmployee)();

    visit(route('human-resources.employees.id', [
        'id' => $employee->getKey(),
        'tab' => 'employee.salary',
    ]))
        ->assertNoSmoke()
        ->assertVisible('[data-tab-name="employee.general"]')
        ->assertMissing('[data-tab-name="employee.salary"]')
        ->assertMissing('input[wire\\:model="employeeSalaryForm.base_salary"]')
        ->assertDontSee(Number::currency(2200));
});

test('personnel costs widgets show the costs', function (): void {
    $workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    foreach (['Developer' => 3000, 'Namesake' => 2000] as $lastname => $baseSalary) {
        $department = app(EmployeeDepartment::class)->create([
            'name' => 'Development',
            'is_active' => true,
        ]);

        app(EmployeeWorkTimeModel::class)->create([
            'employee_id' => ($this->createEmployee)([
                'lastname' => $lastname,
                'employee_department_id' => $department->getKey(),
                'base_salary' => $baseSalary,
            ])->getKey(),
            'work_time_model_id' => $workTimeModel->getKey(),
            'valid_from' => now()->subYear(),
        ]);
    }

    ($this->addPersonnelCostsWidgets)();

    $chart = ($this->widget)('personnel-costs-by-department-chart');
    $list = ($this->widget)('personnel-costs-per-employee-widget');

    $page = visit(route('human-resources.dashboard'))
        ->assertNoSmoke()
        ->assertSeeIn(($this->widget)('personnel-costs-box'), Number::currency(5500))
        ->assertSeeIn($list, 'Test Developer')
        ->assertSeeIn($list, Number::currency(3300))
        ->assertSeeIn($list, 'Test Namesake')
        ->assertSeeIn($list, Number::currency(2200));

    $chartSelector = json_encode($chart);

    expect($page->script(<<<JS
        () => new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject(new Error('Chart did not render')), 15000);
            const check = () => {
                const element = document.querySelector({$chartSelector});
                const chart = element ? Alpine.\$data(element).chart?.instance : null;

                if (chart?.getDatasetMeta(0)?.data?.length) {
                    clearTimeout(timeout);
                    resolve([
                        chart.scales.y.ticks.filter((tick) => tick.label === 'Development').length,
                        chart.getDatasetMeta(0).data.length,
                    ]);
                } else {
                    setTimeout(check, 200);
                }
            };
            check();
        })
    JS))->toBe([2, 2]);
});

test('personnel costs widgets are hidden without their widget permission', function (): void {
    $permissions = collect([
        'personnel-costs-box',
        'personnel-costs-by-department-chart',
        'personnel-costs-per-employee-widget',
    ])
        ->map(fn (string $name): Permission => Permission::findOrCreate(
            'widget.widgets.human-resources.' . $name,
            'web'
        ));

    $this->user->givePermissionTo($permissions->first());

    ($this->addPersonnelCostsWidgets)();

    visit(route('human-resources.dashboard'))
        ->assertNoSmoke()
        ->assertVisible(($this->widget)('personnel-costs-box'))
        ->assertMissing(($this->widget)('personnel-costs-by-department-chart'))
        ->assertMissing(($this->widget)('personnel-costs-per-employee-widget'));
});
