<?php

use FluxErp\Contracts\OffersPrinting;
use FluxErp\Livewire\Settings\DocumentTemplates;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Models\Employee;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(DocumentTemplates::class)
        ->assertOk();
});

test('can create a document template', function (): void {
    Livewire::test(DocumentTemplates::class)
        ->set('documentTemplateForm.name', 'Arbeitsvertrag')
        ->set('documentTemplateForm.model_type', morph_alias(Employee::class))
        ->set('documentTemplateForm.html_body', '<p>Vertrag</p>')
        ->set('documentTemplateForm.is_signable', true)
        ->call('save')
        ->assertReturned(true)
        ->assertHasNoErrors();

    $this->assertDatabaseHas('document_templates', [
        'name' => 'Arbeitsvertrag',
        'model_type' => morph_alias(Employee::class),
        'html_body' => '<p>Vertrag</p>',
        'is_signable' => true,
        'is_active' => true,
    ]);
});

test('a document template without model type is refused', function (): void {
    Livewire::test(DocumentTemplates::class)
        ->set('documentTemplateForm.name', 'Arbeitsvertrag')
        ->call('save')
        ->assertReturned(false)
        ->assertHasErrors('documentTemplateForm.model_type');

    expect(resolve_static(DocumentTemplate::class, 'query')->count())->toBe(0);
});

test('can update a document template', function (): void {
    $template = DocumentTemplate::factory()->create([
        'model_type' => morph_alias(Employee::class),
        'is_active' => true,
    ]);

    Livewire::test(DocumentTemplates::class)
        ->call('edit', $template->getKey())
        ->assertSet('documentTemplateForm.id', $template->getKey())
        ->set('documentTemplateForm.name', 'Verschwiegenheit')
        ->set('documentTemplateForm.is_active', false)
        ->call('save')
        ->assertReturned(true)
        ->assertHasNoErrors();

    expect($template->refresh())
        ->name->toBe('Verschwiegenheit')
        ->is_active->toBeFalse();
});

test('can delete a document template', function (): void {
    $template = DocumentTemplate::factory()->create([
        'model_type' => morph_alias(Employee::class),
    ]);

    Livewire::test(DocumentTemplates::class)
        ->call('edit', $template->getKey())
        ->call('delete', $template->getKey())
        ->assertHasNoErrors();

    $this->assertDatabaseMissing('document_templates', ['id' => $template->getKey()]);
});

test('only printable models can be chosen as model type', function (): void {
    $modelTypes = collect(
        Livewire::test(DocumentTemplates::class)
            ->viewData('modelTypes')
    )
        ->pluck('value');

    expect($modelTypes)->toContain(morph_alias(Employee::class));
    $modelTypes->each(
        fn (string $modelType) => expect(is_a(morphed_model($modelType), OffersPrinting::class, true))
            ->toBeTrue()
    );
});
