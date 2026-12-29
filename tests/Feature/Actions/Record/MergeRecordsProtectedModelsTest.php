<?php

use FluxErp\Actions\Record\MergeRecords;
use FluxErp\Livewire\RecordMerging;
use FluxErp\Models\Permission;
use FluxErp\Models\Product;
use FluxErp\Models\Role;
use FluxErp\Models\Tenant;
use FluxErp\Models\Token;
use FluxErp\Models\User;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

class MergeRecordsTestAdmin extends User
{
    protected $table = 'users';
}

beforeEach(function (): void {
    $this->role = Role::findOrCreate('Test Role', 'web');
    $this->permission = Permission::findOrCreate('test.orders', 'web');
    $this->tenant = Tenant::factory()->create();
    $this->other = User::factory()->create(['language_id' => $this->defaultLanguage->getKey()]);
    $this->other->assignRole($this->role);
    $this->other->givePermissionTo($this->permission);
    $this->other->tenants()->sync([$this->tenant->getKey()]);
    $this->ownRole = Role::findOrCreate('Own Role', 'web');
    $this->ownPermission = Permission::findOrCreate('test.products', 'web');
    $this->user->assignRole($this->ownRole);
    $this->user->givePermissionTo($this->ownPermission);
    $this->role->givePermissionTo($this->permission);
});

function mergeProtected(string $model, int $mainId, int $mergeId): void
{
    try {
        MergeRecords::make([
            'model_type' => morph_alias($model),
            'main_record' => ['id' => $mainId, 'columns' => []],
            'merge_records' => [['id' => $mergeId, 'columns' => []]],
        ])
            ->validate()
            ->execute();
    } catch (ValidationException) {
    }
}

test('merging users leaves both users as they are', function (): void {
    mergeProtected(User::class, $this->user->getKey(), $this->other->getKey());

    expect(User::query()->whereKey($this->other->getKey())->exists())->toBeTrue()
        ->and($this->user->roles()->pluck('name')->all())->toBe(['Own Role'])
        ->and($this->user->permissions()->pluck('name')->all())->toBe(['test.products'])
        ->and($this->user->tenants()->exists())->toBeFalse();
});

test('merging roles leaves both roles as they are', function (): void {
    mergeProtected(Role::class, $this->role->getKey(), $this->ownRole->getKey());

    expect(Role::query()->whereKey($this->ownRole->getKey())->exists())->toBeTrue()
        ->and($this->user->roles()->pluck('name')->all())->toBe(['Own Role']);
});

test('merging permissions leaves both permissions as they are', function (): void {
    mergeProtected(Permission::class, $this->permission->getKey(), $this->ownPermission->getKey());

    expect(Permission::query()->whereKey($this->ownPermission->getKey())->exists())->toBeTrue()
        ->and($this->user->permissions()->pluck('name')->all())->toBe(['test.products']);
});

test('merging tenants leaves both tenants as they are', function (): void {
    mergeProtected(Tenant::class, $this->dbTenant->getKey(), $this->tenant->getKey());

    expect(Tenant::query()->whereKey($this->tenant->getKey())->exists())->toBeTrue()
        ->and($this->other->tenants()->pluck('tenants.id')->all())->toBe([$this->tenant->getKey()]);
});

test('merging tokens leaves both tokens as they are', function (): void {
    $own = Token::query()->create(['name' => 'own']);
    $foreign = Token::query()->create(['name' => 'foreign']);
    $foreign->givePermissionTo(Permission::findOrCreate('test.orders', 'token'));

    mergeProtected(Token::class, $own->getKey(), $foreign->getKey());

    expect(Token::query()->whereKey($foreign->getKey())->exists())->toBeTrue()
        ->and($own->permissions()->exists())->toBeFalse();
});

test('the merge dialog does not load users', function (): void {
    Livewire::test(RecordMerging::class)
        ->dispatch(
            'show-record-merging',
            recordIds: [$this->user->getKey(), $this->other->getKey()],
            modelClass: User::class
        )
        ->assertOk()
        ->assertSet('records', [])
        ->assertSet('mergeRecords.model_type', null)
        ->assertToastNotification(type: 'error');
});

test('a subclass of a protected model cannot be merged either', function (): void {
    expect(MergeRecords::isMergeable(MergeRecordsTestAdmin::class))->toBeFalse()
        ->and(MergeRecords::isMergeable(Product::class))->toBeTrue();
});

test('records of other models can still be merged', function (): void {
    [$main, $merge] = Product::factory()->count(2)->create()->all();

    MergeRecords::make([
        'model_type' => morph_alias(Product::class),
        'main_record' => ['id' => $main->getKey(), 'columns' => []],
        'merge_records' => [['id' => $merge->getKey(), 'columns' => []]],
    ])
        ->validate()
        ->execute();

    expect(Product::query()->whereKey($merge->getKey())->exists())->toBeFalse()
        ->and(Product::query()->whereKey($main->getKey())->exists())->toBeTrue();
});
