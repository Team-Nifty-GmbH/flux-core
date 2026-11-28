<?php

use FluxErp\Actions\DocumentTemplate\CreateDocumentTemplate;
use FluxErp\Actions\Printing;
use FluxErp\Events\DocumentSignedEvent;
use FluxErp\Livewire\Employee\SignatureLinkGenerator;
use FluxErp\Livewire\Features\SignaturePublicLink;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Models\Employee;
use FluxErp\Models\Order;
use FluxErp\View\Printing\PrintableView;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Erika',
        'lastname' => 'Mustermann',
        'is_active' => true,
    ]);
});

function documentTemplate(array $attributes = []): DocumentTemplate
{
    return DocumentTemplate::factory()->create(array_merge(
        [
            'model_type' => morph_alias(Employee::class),
            'is_active' => true,
            'is_signable' => false,
        ],
        $attributes
    ));
}

function printTemplate(Employee $employee, DocumentTemplate $template): string
{
    return Printing::make([
        'model_type' => $employee->getMorphClass(),
        'model_id' => $employee->getKey(),
        'view' => 'document-template-' . $template->getKey(),
        'html' => true,
    ])
        ->validate()
        ->execute()
        ->toHtml();
}

test('active templates of the model type become print views', function (): void {
    $active = documentTemplate();
    $inactive = documentTemplate(['is_active' => false]);
    $otherModel = documentTemplate(['model_type' => morph_alias(Order::class)]);

    $printViews = array_keys($this->employee->resolvePrintViews());

    expect($printViews)->toContain('document-template-' . $active->getKey());
    expect($printViews)->not->toContain('document-template-' . $inactive->getKey());
    expect($printViews)->not->toContain('document-template-' . $otherModel->getKey());
});

test('printing a template fills its placeholders from the model', function (): void {
    $template = documentTemplate([
        'html_body' => '<p>Arbeitsvertrag für <span data-type="blade-variable" data-value="$employee->firstname">'
            . 'Firstname</span> <span data-type="blade-variable" data-value="$model->lastname">Lastname</span></p>',
    ]);

    expect(printTemplate($this->employee, $template))->toContain('Arbeitsvertrag für Erika Mustermann');
});

test('every template of a model prints its own body', function (): void {
    $contract = documentTemplate(['html_body' => '<p>Arbeitsvertrag</p>']);
    $nda = documentTemplate(['html_body' => '<p>Verschwiegenheitserklärung</p>']);

    expect(printTemplate($this->employee, $contract))
        ->toContain('Arbeitsvertrag')
        ->not->toContain('Verschwiegenheitserklärung');
    expect(printTemplate($this->employee, $nda))
        ->toContain('Verschwiegenheitserklärung')
        ->not->toContain('Arbeitsvertrag');
});

test('only signable templates are offered for a signature link', function (): void {
    $signable = documentTemplate(['is_signable' => true]);
    $plain = documentTemplate();

    $unsignedViews = Livewire::test(SignatureLinkGenerator::class, ['modelId' => $this->employee->getKey()])
        ->get('unsignedViews');

    expect($unsignedViews)->toContain('document-template-' . $signable->getKey());
    expect($unsignedViews)->not->toContain('document-template-' . $plain->getKey());
});

test('signing a template stores the signature and prints it into the document', function (): void {
    Storage::fake('local');
    Event::fake([DocumentSignedEvent::class]);
    $template = documentTemplate(['is_signable' => true, 'html_body' => '<p>Arbeitsvertrag</p>']);
    $other = documentTemplate(['is_signable' => true, 'html_body' => '<p>Verschwiegenheitserklärung</p>']);
    $printView = 'document-template-' . $template->getKey();

    Livewire::test(SignaturePublicLink::class, [
        'uuid' => $this->employee->uuid,
        'model' => $this->employee->getMorphClass(),
        'printView' => $printView,
    ])
        ->assertSee('Arbeitsvertrag')
        ->set('signature.file', UploadedFile::fake()->image('signature.png'))
        ->set('signature.custom_properties.name', 'Erika Mustermann')
        ->call('save')
        ->assertReturned(true);
    PrintableView::setLayout('flux::layouts.printing');

    $this->assertDatabaseHas('media', [
        'model_type' => $this->employee->getMorphClass(),
        'model_id' => $this->employee->getKey(),
        'collection_name' => 'signature',
        'name' => 'signature-' . $printView,
    ]);
    Event::assertDispatched(
        DocumentSignedEvent::class,
        fn (DocumentSignedEvent $event) => $event->signature->name === 'signature-' . $printView
    );
    expect(printTemplate($this->employee, $template))->toContain('data:image/png;base64');
    expect(printTemplate($this->employee, $other))->not->toContain('data:image/png;base64');
});

test('a template needs a printable model type', function (): void {
    expect(fn () => CreateDocumentTemplate::make([
        'name' => 'Arbeitsvertrag',
        'model_type' => 'not_a_model',
    ])->validate())->toThrow(ValidationException::class);

    expect(resolve_static(DocumentTemplate::class, 'query')->count())->toBe(0);

    $template = CreateDocumentTemplate::make([
        'name' => 'Arbeitsvertrag',
        'model_type' => morph_alias(Employee::class),
        'html_body' => '<p>Arbeitsvertrag</p>',
    ])
        ->validate()
        ->execute();

    expect($template->model_type)->toBe(morph_alias(Employee::class))
        ->and($template->is_active)->toBeTrue()
        ->and($template->is_signable)->toBeFalse();
});
