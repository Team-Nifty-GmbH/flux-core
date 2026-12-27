<?php

use FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice;
use FluxErp\Models\Permission;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\Role;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
});

function issueShareTargetToken(string $deviceId = 'device-1'): string
{
    $token = test()
        ->actingAs(test()->user, 'web')
        ->postJson('/mobile/share-target/token', ['device_id' => $deviceId])
        ->assertCreated()
        ->json('data.token');

    // the native share sheet has no session, only the token
    test()->flushSession();
    Auth::forgetGuards();

    return $token;
}

test('a guest gets no token', function (): void {
    Auth::forgetGuards();
    Auth::guard('web')->logout();

    $this->postJson('/mobile/share-target/token', ['device_id' => 'device-1'])
        ->assertUnauthorized();
});

test('the token is limited to sharing and expires', function (): void {
    issueShareTargetToken();

    $token = PersonalAccessToken::query()->sole();

    expect($token->abilities)->toBe(['share-target'])
        ->and($token->tokenable->is($this->user))->toBeTrue()
        ->and($token->expires_at->isFuture())->toBeTrue();
});

test('a new token replaces the one of the same device only', function (): void {
    $first = issueShareTargetToken('device-1');
    issueShareTargetToken('device-2');
    issueShareTargetToken('device-1');

    expect(PersonalAccessToken::query()->count())->toBe(2)
        ->and(PersonalAccessToken::findToken($first))->toBeNull();
});

test('the token opens nothing but the share target', function (): void {
    $token = issueShareTargetToken();

    $this->withToken($token)->getJson('/api/auth/token/validate')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($token)->getJson('/api/mobile/share-target/actions?mime_types[]=application/pdf')->assertOk();
});

test('a token with the user ability cannot replace the share target token', function (): void {
    $token = $this->user->createToken('api', ['user'])->plainTextToken;
    Auth::forgetGuards();

    $this->withToken($token)->getJson('/api/mobile/share-target/actions')->assertForbidden();
});

test('logging out revokes the token of this session', function (): void {
    $this->user->createToken('api', ['user']);
    $this->actingAs($this->user, 'web')
        ->postJson('/mobile/share-target/token', ['device_id' => 'device-1'])
        ->assertCreated();

    Auth::guard('web')->logout();

    expect(PersonalAccessToken::query()->pluck('name')->all())->toBe(['api']);
});

test('lists the actions for the shared file types', function (): void {
    $token = issueShareTargetToken();

    $response = $this->withToken($token)
        ->getJson('/api/mobile/share-target/actions?mime_types[]=application/pdf')
        ->assertOk()
        ->assertJsonPath('data.user', $this->user->name);

    expect(collect($response->json('data.actions'))->firstWhere('name', CreatePurchaseInvoice::name()))
        ->toMatchArray(['label' => CreatePurchaseInvoice::label(), 'enabled' => true]);

    $response = $this->withToken($token)
        ->getJson('/api/mobile/share-target/actions?mime_types[]=video/mp4')
        ->assertOk();

    expect(collect($response->json('data.actions'))->firstWhere('name', CreatePurchaseInvoice::name())['enabled'])
        ->toBeFalse();
});

test('creates a purchase invoice from the uploaded file', function (): void {
    $token = issueShareTargetToken();

    $this->withToken($token)
        ->post('/api/mobile/share-target', [
            'action' => CreatePurchaseInvoice::name(),
            'files' => [UploadedFile::fake()->image('Rechnung März.jpeg', 10, 10)],
        ])
        ->assertCreated()
        ->assertJsonPath('data.url', route('accounting.purchase-invoices'));

    $purchaseInvoice = resolve_static(PurchaseInvoice::class, 'query')->sole();

    expect($purchaseInvoice->getFirstMedia('purchase_invoice')->name)->toBe('Rechnung März.jpeg')
        ->and($purchaseInvoice->getRawOriginal('created_by'))->toBe($this->user->getMorphClass() . ':' . $this->user->getKey());
});

test('a file that was uploaded before is refused with a readable message', function (): void {
    $token = issueShareTargetToken();
    $file = UploadedFile::fake()->image('invoice.jpeg', 10, 10);
    CreatePurchaseInvoice::make(['media' => $file])->validate()->execute();

    $this->withToken($token)
        ->post('/api/mobile/share-target', ['action' => CreatePurchaseInvoice::name(), 'files' => [$file]])
        ->assertUnprocessable()
        ->assertJsonPath('errors.hash.0', __('This file has already been uploaded as a purchase invoice.'));

    expect(resolve_static(PurchaseInvoice::class, 'query')->count())->toBe(1);
});

test('the server decides on the file type, not the client', function (): void {
    $token = issueShareTargetToken();

    $this->withToken($token)
        ->post('/api/mobile/share-target', [
            'action' => CreatePurchaseInvoice::name(),
            'files' => [new UploadedFile(__DIR__ . '/ShareTargetTest.php', 'invoice.pdf', 'application/pdf', test: true)],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('files');

    expect(resolve_static(PurchaseInvoice::class, 'query')->count())->toBe(0);
});

test('unknown and foreign actions are refused', function (string $action): void {
    $token = issueShareTargetToken();

    $this->withToken($token)
        ->post('/api/mobile/share-target', [
            'action' => $action,
            'files' => [UploadedFile::fake()->image('invoice.jpeg', 10, 10)],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('action');
})->with(['unknown' => 'does-not.exist', 'no share handler' => 'user.delete']);

test('without the action permission nothing is offered or created', function (): void {
    // init:permissions registers the action permissions for every guard
    Permission::findOrCreate('action.' . CreatePurchaseInvoice::name(), 'web');
    Permission::findOrCreate('action.' . CreatePurchaseInvoice::name(), 'sanctum');
    $token = issueShareTargetToken();

    $response = $this->withToken($token)
        ->getJson('/api/mobile/share-target/actions?mime_types[]=application/pdf')
        ->assertOk();

    expect(collect($response->json('data.actions'))->pluck('name'))->not->toContain(CreatePurchaseInvoice::name());

    $this->withToken($token)
        ->post('/api/mobile/share-target', [
            'action' => CreatePurchaseInvoice::name(),
            'files' => [UploadedFile::fake()->image('invoice.jpeg', 10, 10)],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('action');

    expect(resolve_static(PurchaseInvoice::class, 'query')->count())->toBe(0);
});

test('a permission granted for the web interface counts for the share sheet', function (): void {
    $permission = Permission::findOrCreate('action.' . CreatePurchaseInvoice::name(), 'web');
    Permission::findOrCreate('action.' . CreatePurchaseInvoice::name(), 'sanctum');
    $role = Role::create(['name' => 'Accounting', 'guard_name' => 'web']);
    $role->givePermissionTo($permission);
    $this->user->assignRole($role);
    $token = issueShareTargetToken();

    $response = $this->withToken($token)
        ->getJson('/api/mobile/share-target/actions?mime_types[]=application/pdf')
        ->assertOk();

    expect(collect($response->json('data.actions'))->pluck('name'))->toContain(CreatePurchaseInvoice::name());

    $this->withToken($token)
        ->post('/api/mobile/share-target', [
            'action' => CreatePurchaseInvoice::name(),
            'files' => [UploadedFile::fake()->image('invoice.jpeg', 10, 10)],
        ])
        ->assertCreated();
});
