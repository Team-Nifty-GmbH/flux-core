<?php

use FluxErp\Actions\DocumentTemplate\CreateDocumentTemplate;
use FluxErp\Actions\DocumentTemplate\DeleteDocumentTemplate;
use FluxErp\Actions\DocumentTemplate\UpdateDocumentTemplate;
use FluxErp\Actions\EventSubscription\CreateEventSubscription;
use FluxErp\Actions\Printing;
use FluxErp\Console\Commands\Init\InitPermissions;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Events\DocumentSignedEvent;
use FluxErp\Livewire\Employee\SignatureLinkGenerator;
use FluxErp\Livewire\Features\SignaturePublicLink;
use FluxErp\Models\Activity;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Models\Employee;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Permission;
use FluxErp\Models\PriceList;
use FluxErp\Models\Role;
use FluxErp\Notifications\Order\DocumentSignedNotification;
use FluxErp\View\Printing\DocumentTemplate\DocumentTemplateView;
use FluxErp\View\Printing\DocumentTemplate\SignableDocumentTemplateView;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    foreach (['employee', 'order'] as $morphAlias) {
        $this->user->givePermissionTo(
            Permission::findOrCreate(
                print_view_to_permission('document-template', $morphAlias),
                'web'
            )
        );
    }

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
            . 'Firstname</span> <span data-type="blade-variable" data-value="$employee->lastname">Lastname</span></p>',
    ]);

    expect(printTemplate($this->employee, $template))
        ->toContain('Arbeitsvertrag für Erika Mustermann');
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

    $unsignedViews = Livewire::test(
        SignatureLinkGenerator::class,
        ['modelId' => $this->employee->getKey()]
    )
        ->get('unsignedViews');

    expect($unsignedViews)->toContain('document-template-' . $signable->getKey());
    expect($unsignedViews)->not->toContain('document-template-' . $plain->getKey());
});

test('signing a template files the signed pdf and later prints stay unsigned', function (): void {
    Storage::fake('local');
    $template = documentTemplate([
        'name' => 'Arbeitsvertrag',
        'is_signable' => true,
        'html_body' => '<p>Arbeitsvertrag</p>',
    ]);
    $printView = $template->printViewName();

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

    $this->assertDatabaseHas('media', [
        'model_type' => $this->employee->getMorphClass(),
        'model_id' => $this->employee->getKey(),
        'collection_name' => 'signature',
        'name' => 'signature-' . $printView,
    ]);
    $signedPdf = $this->employee->media()->where('collection_name', 'documents')->sole();
    expect($signedPdf->mime_type)->toBe('application/pdf')
        ->and($signedPdf->name)->toContain('arbeitsvertrag');
    expect(printTemplate($this->employee, $template))->not->toContain('data:image/png;base64');
});

test('a signed template embeds its signature when filed', function (): void {
    Storage::fake('local');
    $template = documentTemplate(['is_signable' => true]);
    $this->employee->addMedia(UploadedFile::fake()->image('signature.png'))
        ->usingName('signature-' . $template->printViewName())
        ->toMediaCollection('signature', 'local');

    $html = SignableDocumentTemplateView::make($this->employee)
        ->setPrintViewName($template->printViewName())
        ->embedSignature()
        ->renderAndHydrate()
        ->toHtml();

    expect($html)->toContain('data:image/png;base64');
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

test('templates show their name instead of the print view key', function (): void {
    $template = documentTemplate(['name' => 'Arbeitsvertrag', 'is_signable' => true]);

    expect($this->employee->getPrintViewLabel($template->printViewName()))->toBe('Arbeitsvertrag');

    Livewire::test(SignatureLinkGenerator::class, ['modelId' => $this->employee->getKey()])
        ->assertSeeText('Arbeitsvertrag')
        ->assertDontSeeText($template->printViewName());
});

test('order templates follow the print layouts of the order type', function (): void {
    $orderType = OrderType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['order_type_enum' => OrderTypeEnum::Order->value, 'print_layouts' => ['offer']]);
    $order = Order::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'order_type_id' => $orderType->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'address_invoice_id' => Address::factory()->create([
            'contact_id' => Contact::factory()->create()->getKey(),
        ])->getKey(),
    ]);
    $template = documentTemplate([
        'model_type' => morph_alias(Order::class),
        'name' => 'Rahmenvertrag',
    ]);

    expect($order->resolvePrintViews())->not->toHaveKey($template->printViewName());

    $orderType->update(['print_layouts' => ['offer', $template->printViewName()]]);

    expect($order->refresh()->resolvePrintViews())->toHaveKey($template->printViewName());
});

test('whoever creates a signature link is told when it is signed', function (): void {
    config(['queue.default' => 'sync']);
    Notification::fake();
    Storage::fake('local');
    $template = documentTemplate(['is_signable' => true]);

    Livewire::test(SignatureLinkGenerator::class, ['modelId' => $this->employee->getKey()])
        ->call('setPublicLink', $template->printViewName());

    auth()->logout();
    Livewire::test(SignaturePublicLink::class, [
        'uuid' => $this->employee->uuid,
        'model' => $this->employee->getMorphClass(),
        'printView' => $template->printViewName(),
    ])
        ->set('signature.file', UploadedFile::fake()->image('signature.png'))
        ->set('signature.custom_properties.name', 'Erika Mustermann')
        ->call('save')
        ->assertReturned(true);

    Notification::assertSentTo($this->user, DocumentSignedNotification::class);
});

test('existing signature subscriptions follow the moved event', function (): void {
    $subscription = $this->user->subscribeNotificationChannel(
        $this->employee->broadcastChannel(),
        'FluxErp\Events\Order\DocumentSignedEvent'
    );

    (require __DIR__ . '/../../database/migrations/2026_11_28_000011_rename_document_signed_event_in_event_subscriptions_table.php')->up();

    expect($subscription->refresh()->event)->toBe(DocumentSignedEvent::class);
});

test('the signature page refuses a print view that cannot be signed', function (): void {
    $plain = documentTemplate(['html_body' => '<p>Gehaltsabrechnung</p>']);

    auth()->logout();
    Livewire::test(SignaturePublicLink::class, [
        'uuid' => $this->employee->uuid,
        'model' => $this->employee->getMorphClass(),
        'printView' => $plain->printViewName(),
    ])
        ->assertNotFound();
});

test('a guest cannot switch the signature page to another document', function (): void {
    $signable = documentTemplate(['is_signable' => true, 'html_body' => '<p>Arbeitsvertrag</p>']);
    $other = documentTemplate(['is_signable' => true, 'html_body' => '<p>Gehaltsabrechnung</p>']);

    auth()->logout();
    $component = Livewire::test(SignaturePublicLink::class, [
        'uuid' => $this->employee->uuid,
        'model' => $this->employee->getMorphClass(),
        'printView' => $signable->printViewName(),
    ]);

    expect(fn () => $component->set('printView', $other->printViewName()))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => $component->set('model', morph_alias(Order::class)))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

test('order types can pick order templates as print layout', function (): void {
    $template = documentTemplate([
        'model_type' => morph_alias(Order::class),
        'name' => 'Rahmenvertrag',
    ]);

    $printViews = Livewire::test(FluxErp\Livewire\Settings\OrderTypes::class)
        ->viewData('printViews');

    expect(collect($printViews)->firstWhere('value', $template->printViewName()))
        ->toBe(['value' => $template->printViewName(), 'label' => 'Rahmenvertrag']);
});

test('templates share one print permission per model type', function (): void {
    $template = documentTemplate(['model_type' => morph_alias(Order::class)]);
    $role = Role::findOrCreate('Accounting', 'web');
    Permission::query()->where('name', 'like', 'print.%.document-template')->delete();

    Artisan::call(InitPermissions::class);

    expect(app(Order::class)->getAvailableViews())->not->toContain($template->printViewName())
        ->and(
            Permission::query()
                ->where('name', 'like', 'print.%.document-template-%')
                ->exists()
        )
        ->toBeFalse()
        ->and(
            Permission::query()
                ->where('name', 'print.order.document-template')
                ->pluck('guard_name')
                ->sort()
                ->values()
                ->all()
        )
        ->toBe(['token', 'web'])
        ->and($role->refresh()->hasPermissionTo('print.employee.document-template'))->toBeTrue();
});

test('templates need the template print permission of their model type', function (): void {
    $template = documentTemplate();
    $this->user->revokePermissionTo('print.employee.document-template');

    expect($this->employee->resolvePrintViews())->not->toHaveKey($template->printViewName())
        ->and(fn () => printTemplate($this->employee, $template))
        ->toThrow(UnauthorizedException::class);

    $this->user->givePermissionTo('print.employee.document-template');

    expect($this->employee->refresh()->resolvePrintViews())->toHaveKey($template->printViewName());
});

test('the employee signature links cannot be moved to another employee', function (): void {
    $other = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'is_active' => true,
    ]);

    $component = Livewire::test(
        SignatureLinkGenerator::class,
        ['modelId' => $this->employee->getKey()]
    );

    expect(fn () => $component->set('modelId', $other->getKey()))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

test('signature links need access to the employee', function (): void {
    $template = documentTemplate(['is_signable' => true]);
    Permission::findOrCreate(route_to_permission('human-resources.employees.id', false), 'web');

    Livewire::test(SignatureLinkGenerator::class, ['modelId' => $this->employee->getKey()])
        ->assertForbidden();

    $this->user->givePermissionTo(route_to_permission('human-resources.employees.id', false));

    Livewire::test(SignatureLinkGenerator::class, ['modelId' => $this->employee->getKey()])
        ->call('setPublicLink', $template->printViewName())
        ->assertSet(
            'generatedUrls',
            fn (array $urls) => array_key_exists($template->printViewName(), $urls)
        );
});

test('a failing filing of the signed pdf keeps the signature and reports the error', function (): void {
    Storage::fake('local');
    Log::spy();
    app()->bind(SignableDocumentTemplateView::class, FailingSignableDocumentTemplateView::class);
    $template = documentTemplate(['is_signable' => true]);

    auth()->logout();
    Livewire::test(SignaturePublicLink::class, [
        'uuid' => $this->employee->uuid,
        'model' => $this->employee->getMorphClass(),
        'printView' => $template->printViewName(),
    ])
        ->set('signature.file', UploadedFile::fake()->image('signature.png'))
        ->set('signature.custom_properties.name', 'Erika Mustermann')
        ->call('save')
        ->assertReturned(true);

    expect($this->employee->media()->where('collection_name', 'signature')->exists())->toBeTrue();
    Log::shouldHaveReceived('warning')
        ->withArgs(
            fn (string $message, array $context) => data_get($context, 'exception')?->getMessage()
                === 'Filing failed'
        )
        ->once();
});

class FailingSignableDocumentTemplateView extends SignableDocumentTemplateView
{
    public function print(): static
    {
        throw new RuntimeException('Filing failed');
    }
}

test('templates are loaded once per request for print views and labels', function (): void {
    $template = documentTemplate(['name' => 'Arbeitsvertrag', 'is_signable' => true]);
    $employees = collect([$this->employee])->merge(
        app(Employee::class)->newQuery()->whereKeyNot($this->employee->getKey())->get()
    )->push(app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'is_active' => true,
    ]));
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'from `document_templates`')) {
            $queries++;
        }
    });

    $employees->each(function (Employee $employee) use ($template): void {
        $employee->resolvePrintViews();
        $employee->getPrintViewLabel($template->printViewName());
    });

    expect(SignableDocumentTemplateView::getLabel($template->printViewName()))
        ->toBe('Arbeitsvertrag')
        ->and($queries)->toBe(1);

    $later = documentTemplate(['name' => 'Zeugnis']);

    expect($this->employee->refresh()->resolvePrintViews())->toHaveKey($later->printViewName());
});

test('the former order event class still works for one release', function (): void {
    expect(is_subclass_of('FluxErp\Events\Order\DocumentSignedEvent', DocumentSignedEvent::class))
        ->toBeTrue();
});

test('a template view without print view name refuses to guess the template', function (): void {
    documentTemplate(['html_body' => '<p>Arbeitsvertrag</p>']);
    documentTemplate(['html_body' => '<p>Gehaltsabrechnung</p>']);

    expect(fn () => DocumentTemplateView::make($this->employee)->getTemplate())
        ->toThrow(LogicException::class);
});

test('the activity log names the printed template', function (): void {
    $template = documentTemplate(['name' => 'Arbeitsvertrag']);

    DocumentTemplateView::make($this->employee)
        ->setPrintViewName($template->printViewName())
        ->print();

    expect(
        Activity::query()
            ->where('subject_type', $this->employee->getMorphClass())
            ->where('subject_id', $this->employee->getKey())
            ->where('event', 'pdf_created')
            ->value('description')
    )
        ->toBe('Arbeitsvertrag PDF created');
});

test('a template chosen as print layout of an order type cannot be deleted', function (): void {
    $template = documentTemplate(['model_type' => morph_alias(Order::class)]);
    $orderType = OrderType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create([
            'order_type_enum' => OrderTypeEnum::Order->value,
            'print_layouts' => ['offer', $template->printViewName()],
        ]);

    expect(fn () => DeleteDocumentTemplate::make(['id' => $template->getKey()])->validate())
        ->toThrow(ValidationException::class);

    $orderType->update(['print_layouts' => ['offer']]);

    DeleteDocumentTemplate::make(['id' => $template->getKey()])
        ->validate()
        ->execute();

    expect(
        resolve_static(DocumentTemplate::class, 'query')
            ->whereKey($template->getKey())
            ->exists()
    )
        ->toBeFalse();
});

test('a refused signature subscription still creates the link and is reported', function (): void {
    Log::spy();
    app()->bind(CreateEventSubscription::class, RefusingCreateEventSubscription::class);
    $template = documentTemplate(['is_signable' => true]);

    Livewire::test(SignatureLinkGenerator::class, ['modelId' => $this->employee->getKey()])
        ->call('setPublicLink', $template->printViewName())
        ->assertSet(
            'generatedUrls',
            fn (array $urls) => array_key_exists($template->printViewName(), $urls)
        );

    Log::shouldHaveReceived('warning')
        ->withArgs(
            fn (string $message, array $context) => data_get($context, 'exception')
                instanceof ValidationException
        )
        ->once();
});

class RefusingCreateEventSubscription extends CreateEventSubscription
{
    protected function validateData(): void
    {
        throw ValidationException::withMessages(['channel' => ['Refused']]);
    }
}

test('a signed link works for a logged in user without the template print permission', function (): void {
    config(['queue.default' => 'sync']);
    Storage::fake('local');
    $this->user->revokePermissionTo('print.employee.document-template');
    $template = documentTemplate(['is_signable' => true, 'html_body' => '<p>Arbeitsvertrag</p>']);

    Livewire::test(SignaturePublicLink::class, [
        'uuid' => $this->employee->uuid,
        'model' => $this->employee->getMorphClass(),
        'printView' => $template->printViewName(),
    ])
        ->assertSee('Arbeitsvertrag')
        ->set('signature.file', UploadedFile::fake()->image('signature.png'))
        ->set('signature.custom_properties.name', 'Erika Mustermann')
        ->call('save')
        ->assertReturned(true);

    expect($this->employee->media()->where('collection_name', 'documents')->exists())->toBeTrue();
});

test('a new lifecycle of a worker sees templates created elsewhere', function (): void {
    $template = documentTemplate();
    expect($this->employee->resolvePrintViews())->toHaveKey($template->printViewName());

    $id = DB::table('document_templates')->insertGetId([
        'uuid' => Str::uuid()->toString(),
        'model_type' => morph_alias(Employee::class),
        'name' => 'Zeugnis',
        'is_signable' => false,
        'is_active' => true,
    ]);
    app()->forgetScopedInstances();

    expect($this->employee->resolvePrintViews())->toHaveKey('document-template-' . $id);
});

test('template views stay hidden until their print permission exists', function (): void {
    $template = documentTemplate();
    Permission::query()->where('name', 'print.employee.document-template')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect($this->employee->refresh()->resolvePrintViews())
        ->not->toHaveKey($template->printViewName());
});

test('a template chosen as print layout of an order type cannot be deactivated', function (): void {
    $template = documentTemplate(['model_type' => morph_alias(Order::class)]);
    OrderType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create([
            'order_type_enum' => OrderTypeEnum::Order->value,
            'print_layouts' => ['offer', $template->printViewName()],
        ]);

    expect(
        fn () => UpdateDocumentTemplate::make([
            'id' => $template->getKey(),
            'is_active' => false,
        ])
            ->validate()
    )
        ->toThrow(ValidationException::class);

    UpdateDocumentTemplate::make(['id' => $template->getKey(), 'name' => 'Rahmenvertrag'])
        ->validate()
        ->execute();

    expect($template->refresh()->is_active)->toBeTrue()
        ->and($template->name)->toBe('Rahmenvertrag');
});
