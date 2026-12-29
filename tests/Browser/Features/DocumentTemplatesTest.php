<?php

use FluxErp\Models\DocumentTemplate;
use FluxErp\Models\Employee;
use FluxErp\Models\Permission;

test('the template editor offers the variables of the chosen model type', function (): void {
    $page = visit(route('settings.document-templates'))->assertNoSmoke();

    $page->script(<<<'JS'
        () => Livewire.all().find((c) => c.name === 'settings.document-templates').$wire.edit()
    JS);
    waitForCondition($page, "() => document.querySelector('[x-ref^=\"editor-\"]')?.offsetParent !== null");
    $page->script(<<<'JS'
        () => Livewire.all().find((c) => c.name === 'settings.document-templates').$wire.set('documentTemplateForm.model_type', 'employee')
    JS);

    waitForCondition(
        $page,
        "() => Object.values(Alpine.\$data(document.querySelector('[x-ref^=\"editor-\"]').closest('[x-data*=\"setupEditor\"]')).bladeVariables || {}).some((v) => v.label === 'Employee Number')",
        10000
    );

    $page->assertNoSmoke();
});

test('the documents tab of an employee offers templates and a signature link', function (): void {
    $this->user->givePermissionTo(
        Permission::findOrCreate(print_view_to_permission('document-template', 'employee'), 'web')
    );
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Erika',
        'lastname' => 'Mustermann',
        'is_active' => true,
    ]);
    DocumentTemplate::factory()->create([
        'model_type' => morph_alias(Employee::class),
        'name' => 'Arbeitsvertrag',
        'is_active' => true,
        'is_signable' => true,
    ]);

    $page = visit(
        route(
            'human-resources.employees.id',
            ['id' => $employee->getKey(), 'tab' => 'employee.attachments']
        )
    )
        ->assertNoSmoke();

    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('button')].some((button) => button.innerText.includes('Add Signature'))",
        10000
    );
    $page->click('button:has-text("Create Documents")');
    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('[id^=\"create-documents-\"]')].some((modal) => modal.offsetParent !== null && modal.innerText.includes('Arbeitsvertrag'))",
        10000
    );

    $page->assertNoSmoke();
});

test('editing a template shows the translated model type', function (): void {
    $template = DocumentTemplate::factory()->create([
        'model_type' => morph_alias(Employee::class),
        'name' => 'Arbeitsvertrag',
    ]);
    $page = visit(route('settings.document-templates'))->assertNoSmoke();

    $page->script(
        '() => Livewire.all().find((c) => c.name === \'settings.document-templates\').$wire.edit('
        . $template->getKey() . ')'
    );

    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('input[readonly]')].some((input) => input.value === 'Employee')",
        10000
    );

    $page->assertNoSmoke();
});
