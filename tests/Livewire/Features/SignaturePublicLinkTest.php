<?php

use FluxErp\Actions\Printing;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\Features\SignaturePublicLink;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Notifications\Order\DocumentSignedNotification;
use FluxErp\States\Order\Draft;
use FluxErp\States\Order\InReview;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Channels\BroadcastChannel;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $tenant = Tenant::factory()->create([
        'is_default' => true,
    ]);
    $currency = Currency::factory()->create([
        'is_default' => true,
    ]);
    $contact = Contact::factory()
        ->hasAttached(factory: $tenant, relationship: 'tenants')
        ->create();
    $priceList = PriceList::factory()->create([
        'is_default' => true,
    ]);

    $paymentType = PaymentType::factory()
        ->hasAttached(factory: $tenant, relationship: 'tenants')
        ->create([
            'is_default' => true,
        ]);

    $orderType = OrderType::factory()
        ->hasAttached(factory: $tenant, relationship: 'tenants')
        ->create([
            'order_type_enum' => OrderTypeEnum::Order->value,
            'print_layouts' => ['order-confirmation'],
        ]);

    $address = Address::factory()->create([
        'contact_id' => $contact->id,
        'is_delivery_address' => true,
        'is_invoice_address' => true,
        'is_main_address' => true,
    ]);

    $this->order = Order::factory()->create([
        'tenant_id' => $tenant->id,
        'currency_id' => $currency->id,
        'address_invoice_id' => $address->id,
        'price_list_id' => $priceList->id,
        'payment_type_id' => $paymentType->id,
        'order_type_id' => $orderType->id,
    ]);
});

test('renders successfully', function (): void {
    $this->withoutVite();

    Livewire::test(
        SignaturePublicLink::class,
        [
            'uuid' => $this->order->uuid,
            'model' => $this->order->getMorphClass(),
            'printView' => array_keys($this->order->resolvePrintViews())[0],
        ]
    )
        ->assertOk()
        ->assertSet('uuid', $this->order->uuid)
        ->assertSet('model', $this->order->getMorphClass())
        ->assertSet('printView', array_keys($this->order->resolvePrintViews())[0])
        ->assertSet('signature.stagedFiles', [])
        ->assertSet('signature.id', null);
});

test('the signature page renders with its layout', function (): void {
    $this->withoutVite();
    auth()->logout();

    $this->get(URL::signedRoute('signature.public', [
        'uuid' => $this->order->uuid,
        'model' => $this->order->getMorphClass(),
        'print-view' => array_keys($this->order->resolvePrintViews())[0],
    ]))
        ->assertOk()
        ->assertSee(__('Sign here'));
});

test('upload signature', function (): void {
    $this->withoutVite();

    Storage::fake('local');
    $file = UploadedFile::fake()->image('signature.png');

    Livewire::test(
        SignaturePublicLink::class,
        [
            'uuid' => $this->order->uuid,
            'model' => $this->order->getMorphClass(),
            'printView' => array_keys($this->order->resolvePrintViews())[0],
        ]
    )
        ->set('signature.file', $file)
        ->set('signature.custom_properties.name', 'John Doe')
        ->assertCount('signature.stagedFiles', 1)
        ->call('save')
        ->assertReturned(true);

    $this->assertDatabaseHas('media', [
        'model_id' => $this->order->id,
        'model_type' => $this->order->getMorphClass(),
        'collection_name' => 'signature',
        'name' => 'signature-' . array_keys($this->order->resolvePrintViews())[0],
        'custom_properties->name' => 'John Doe',
    ]);
});

function signOrder(Order $order, ?string $printView = null): void
{
    Livewire::test(
        SignaturePublicLink::class,
        [
            'uuid' => $order->uuid,
            'model' => $order->getMorphClass(),
            'printView' => $printView ?? array_keys($order->resolvePrintViews())[0],
        ]
    )
        ->set('signature.file', UploadedFile::fake()->image('signature.png'))
        ->set('signature.custom_properties.name', 'John Doe')
        ->call('save')
        ->assertReturned(true);
}

test('signing notifies the creator and the agent of the order', function (): void {
    config(['queue.default' => 'sync']);
    Notification::fake();
    Storage::fake('local');

    $agent = User::factory()->create(['is_active' => true]);
    $order = Order::factory()->create(
        array_merge(
            $this->order->only([
                'tenant_id',
                'currency_id',
                'address_invoice_id',
                'price_list_id',
                'payment_type_id',
                'order_type_id',
            ]),
            ['agent_id' => $agent->getKey()]
        )
    );

    auth()->logout();
    signOrder($order);

    foreach ([$this->user, $agent] as $user) {
        Notification::assertSentTo(
            $user,
            DocumentSignedNotification::class,
            fn (DocumentSignedNotification $notification, array $channels) => in_array(BroadcastChannel::class, $channels)
                && in_array(DatabaseChannel::class, $channels)
        );
        expect($user->receivesBroadcastNotificationsOn())->toBe('user.' . $user->getKey());
    }
});

test('changing the agent moves the signature subscription to the new agent', function (): void {
    config(['queue.default' => 'sync']);
    Notification::fake();
    Storage::fake('local');

    $formerAgent = User::factory()->create(['is_active' => true]);
    $agent = User::factory()->create(['is_active' => true]);
    $this->order->update(['agent_id' => $formerAgent->getKey()]);
    $this->order->update(['agent_id' => $agent->getKey()]);

    auth()->logout();
    signOrder($this->order);

    Notification::assertSentTo($agent, DocumentSignedNotification::class);
    Notification::assertNotSentTo($formerAgent, DocumentSignedNotification::class);
});

test('signing an offer puts the order in review', function (): void {
    Storage::fake('local');
    $this->order->orderType->update(['print_layouts' => ['offer']]);

    auth()->logout();
    signOrder($this->order->refresh(), 'offer');

    expect($this->order->refresh()->state)->toBeInstanceOf(InReview::class);
});

test('signing a delivery note keeps the order state', function (): void {
    Storage::fake('local');
    $this->order->orderType->update(['print_layouts' => ['delivery-note']]);

    auth()->logout();
    signOrder($this->order->refresh(), 'delivery-note');

    expect($this->order->refresh()->state)->toBeInstanceOf(Draft::class);
});

test('showing the signature page keeps the print layout for later documents', function (): void {
    $this->order->orderType->update(['print_layouts' => ['order-confirmation']]);

    Livewire::test(
        SignaturePublicLink::class,
        [
            'uuid' => $this->order->refresh()->uuid,
            'model' => $this->order->getMorphClass(),
            'printView' => 'order-confirmation',
        ]
    )
        ->assertOk();

    $html = Printing::make([
        'model_type' => $this->order->getMorphClass(),
        'model_id' => $this->order->getKey(),
        'view' => 'order-confirmation',
        'html' => true,
    ])
        ->validate()
        ->execute()
        ->toHtml();

    expect($html)->toContain('<html');
});

function signaturePublicLink(Order $order): Testable
{
    return Livewire::test(
        SignaturePublicLink::class,
        [
            'uuid' => $order->uuid,
            'model' => $order->getMorphClass(),
            'printView' => array_keys($order->resolvePrintViews())[0],
        ]
    )
        ->set('signature.custom_properties.name', 'John Doe');
}

test('saving ignores staged media ids sent by the client', function (string $owner, bool $shouldDelete): void {
    $this->withoutVite();
    Storage::fake('local');
    Storage::fake('public');

    $existing = ($owner === 'order' ? $this->order : Contact::factory()->create())
        ->addMedia(UploadedFile::fake()->image('keep.png'))
        ->toMediaCollection($owner === 'order' ? 'signature' : 'default');

    signaturePublicLink($this->order)
        ->set('signature.stagedFiles', [['id' => $existing->getKey(), 'shouldDelete' => $shouldDelete]])
        ->call('save')
        ->assertReturned(false);

    $existing = $existing->fresh();

    expect($existing)->not->toBeNull()
        ->and($existing->name)->toBe('keep')
        ->and($existing->model_type)->toBe($owner === 'order' ? $this->order->getMorphClass() : morph_alias(Contact::class));
})->with([
    'existing signature of the order' => 'order',
    'media of another record' => 'contact',
])->with([
    'rename' => false,
    'delete' => true,
]);

test('saving does not read a file path sent by the client', function (): void {
    $this->withoutVite();
    Storage::fake('local');

    $path = tempnam(sys_get_temp_dir(), 'flux-media-');
    $image = UploadedFile::fake()->image('file.png');
    copy($image->getRealPath(), $path);

    signaturePublicLink($this->order)
        ->set('signature.stagedFiles', [['name' => 'file', 'file_name' => 'file.png', 'media' => $path]])
        ->call('save')
        ->assertReturned(false);

    expect($this->order->getMedia('signature'))->toBeEmpty()
        ->and(file_exists($path))->toBeTrue();

    unlink($path);
});

test('saving does not accept an unsigned temporary file name', function (): void {
    $this->withoutVite();
    Storage::fake('local');

    $component = signaturePublicLink($this->order)
        ->set('signature.file', UploadedFile::fake()->image('signature.png'));
    $temporaryFilename = $component->get('signature.stagedFiles.0.temporary_filename');

    $component
        ->set('signature.stagedFiles', [['name' => 'file', 'temporary_filename' => $temporaryFilename, 'upload' => 'invalid:' . $temporaryFilename]])
        ->call('save')
        ->assertReturned(false);

    expect($this->order->getMedia('signature'))->toBeEmpty();
});

test('saving does not fetch a remote source sent by the client', function (): void {
    $this->withoutVite();
    Storage::fake('local');

    signaturePublicLink($this->order)
        ->set('signature.stagedFiles', [[
            'name' => 'file',
            'file_name' => 'file.png',
            'media' => 'http://127.0.0.1:1/file.png',
            'media_type' => 'Url',
        ]])
        ->call('save')
        ->assertReturned(false);

    expect($this->order->getMedia('signature'))->toBeEmpty();
});

test('the source of a media upload form cannot be set by the client', function (string $property, mixed $value): void {
    $this->withoutVite();

    signaturePublicLink($this->order)->set('signature.' . $property, $value);
})
    ->with([
        'media' => ['media', '/etc/hosts'],
        'media_type' => ['media_type', 'Url'],
        'model_type' => ['model_type', 'contact'],
        'model_id' => ['model_id', 1],
        'collection_name' => ['collection_name', 'default'],
        'disk' => ['disk', 'local'],
    ])
    ->throws(CannotUpdateLockedPropertyException::class);
