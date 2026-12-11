<?php

use FluxErp\Livewire\Employee\Attachments;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Models\Employee;
use FluxErp\Models\Permission;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->user->givePermissionTo(
        Permission::findOrCreate(print_view_to_permission('document-template', 'employee'), 'web')
    );
    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Erika',
        'lastname' => 'Mustermann',
        'is_active' => true,
    ]);
    $this->template = DocumentTemplate::factory()->create([
        'model_type' => morph_alias(Employee::class),
        'name' => 'Arbeitsvertrag',
        'html_body' => '<p>Arbeitsvertrag</p>',
        'is_active' => true,
        'is_signable' => true,
    ]);
});

test('renders successfully', function (): void {
    Livewire::test(Attachments::class)
        ->assertOk();
});

test('offers the templates of the employee with their name', function (): void {
    Livewire::test(Attachments::class, ['modelId' => $this->employee->getKey()])
        ->call('openCreateDocumentsModal')
        ->assertSet('printLayouts', [[
            'layout' => $this->template->printViewName(),
            'label' => 'Arbeitsvertrag',
            'is_printable' => true,
        ]]);
});

test('creating a document from a template files it with the employee', function (): void {
    Storage::fake('local');

    $component = Livewire::test(Attachments::class, ['modelId' => $this->employee->getKey()])
        ->set('selectedPrintLayouts.force', [$this->template->printViewName()])
        ->call('createDocuments')
        ->assertHasNoErrors();

    $media = $this->employee->media()->where('collection_name', 'documents')->sole();
    expect($media->mime_type)->toBe('application/pdf');
    expect(
        collect($component->get('mediaTree'))->firstWhere('slug', 'documents')['children']
    )->toHaveCount(1);
});

test('creating documents needs access to the employee', function (): void {
    Storage::fake('local');
    Permission::findOrCreate(route_to_permission('human-resources.employees.id', false), 'web');

    Livewire::test(Attachments::class, ['modelId' => $this->employee->getKey()])
        ->set('selectedPrintLayouts.force', [$this->template->printViewName()])
        ->call('createDocuments')
        ->assertForbidden();

    expect($this->employee->media()->where('collection_name', 'documents')->exists())->toBeFalse();
});

test('hides document creation and signature links without access to the employee', function (): void {
    Permission::findOrCreate(route_to_permission('human-resources.employees.id', false), 'web');

    Livewire::test(Attachments::class, ['modelId' => $this->employee->getKey()])
        ->assertDontSeeText(__('Create Documents'))
        ->assertDontSeeLivewire('employee.signature-link-generator');

    $this->user->givePermissionTo(route_to_permission('human-resources.employees.id', false));

    Livewire::test(Attachments::class, ['modelId' => $this->employee->getKey()])
        ->assertSeeText(__('Create Documents'))
        ->assertSeeLivewire('employee.signature-link-generator');
});
