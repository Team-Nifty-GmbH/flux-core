<?php

use FluxErp\Actions\Record\MergeRecords;
use FluxErp\Models\Address;
use FluxErp\Models\Category;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Project;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;

class MergeTestProject extends Model
{
    public $timestamps = false;

    // A default of the model must never overwrite what is stored on a moved record.
    protected $attributes = ['description' => 'default'];

    protected $guarded = [];

    protected $table = 'projects';

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}

beforeEach(function (): void {
    [$this->main, $this->merge] = collect([1, 2])
        ->map(function (): Contact {
            $contact = Contact::factory()->create();
            Address::factory()->create([
                'contact_id' => $contact->getKey(),
                'language_id' => $this->defaultLanguage->getKey(),
                'is_main_address' => true,
            ]);

            return $contact;
        })
        ->all();

    $this->mergeContacts = fn () => MergeRecords::make([
        'model_type' => morph_alias(Contact::class),
        'main_record' => ['id' => $this->main->getKey(), 'columns' => []],
        'merge_records' => [['id' => $this->merge->getKey(), 'columns' => []]],
    ])
        ->validate()
        ->execute();
});

test('records that point to the merged record follow it without a relation on its side', function (): void {
    $project = Project::factory()->create([
        'contact_id' => $this->merge->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
    $trashed = Project::factory()->create([
        'contact_id' => $this->merge->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
    $trashed->delete();
    $other = Project::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
    $otherContactId = $other->contact_id;
    $user = User::factory()->create(['language_id' => $this->defaultLanguage->getKey()]);
    $user->forceFill(['contact_id' => $this->merge->getKey()])->saveQuietly();

    ($this->mergeContacts)();

    expect($project->refresh()->contact_id)->toBe($this->main->getKey())
        ->and(Project::withTrashed()->whereKey($trashed->getKey())->value('contact_id'))->toBe($this->merge->getKey())
        ->and($other->refresh()->contact_id)->toBe($otherContactId)
        ->and($user->refresh()->contact_id)->toBe($this->main->getKey())
        ->and(Contact::query()->whereKey($this->merge->getKey())->exists())->toBeFalse();
});

test('a reference that cannot be moved names the record and leaves everything as it was', function (): void {
    Exceptions::fake();

    $project = Project::factory()->create([
        'contact_id' => $this->merge->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
    $connection = ContactBankConnection::factory()->create(['contact_id' => $this->merge->getKey()]);
    $address = $this->merge->refresh()->mainAddress;
    $exception = null;

    DB::beforeExecuting(function (string $query, array $bindings): void {
        if (str_starts_with($query, 'update `projects`')) {
            throw new UniqueConstraintViolationException('mysql', $query, $bindings, new PDOException('Duplicate entry'));
        }
    });

    try {
        DB::transaction(fn () => ($this->mergeContacts)());
    } catch (ValidationException $exception) {
    }

    expect(data_get($exception?->errors(), 'contact_id.0'))
        ->toBe('Project ' . $project->getKey() . ' could not be moved because the kept record already has its own, nothing was merged.')
        ->and($project->refresh()->contact_id)->toBe($this->merge->getKey())
        ->and($connection->refresh()->contact_id)->toBe($this->merge->getKey())
        ->and($address->refresh()->contact_id)->toBe($this->merge->getKey())
        ->and($address->is_main_address)->toBeTrue()
        ->and(Contact::query()->whereKey($this->merge->getKey())->exists())->toBeTrue();
});

test('bank connections and categories follow the merged contact', function (): void {
    $connection = ContactBankConnection::factory()->create(['contact_id' => $this->merge->getKey()]);
    [$shared, $own] = Category::factory()->count(2)->create(['model_type' => morph_alias(Contact::class)])->all();
    $this->main->categories()->attach($shared);
    $this->merge->categories()->attach([$shared->getKey(), $own->getKey()]);

    ($this->mergeContacts)();

    expect($connection->refresh()->contact_id)->toBe($this->main->getKey())
        ->and($this->main->categories()->pluck('categories.id')->sort()->values()->all())
        ->toBe([$shared->getKey(), $own->getKey()]);
});

test('the model of a package follows as soon as it is in the morph map', function (): void {
    $project = Project::factory()->create([
        'contact_id' => $this->merge->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'description' => 'kept',
    ]);
    $map = Relation::morphMap();
    Relation::morphMap([...Arr::except($map, 'project'), 'merge_test_project' => MergeTestProject::class], false);

    try {
        ($this->mergeContacts)();
    } finally {
        Relation::morphMap($map, false);
    }

    expect($project->refresh()->contact_id)->toBe($this->main->getKey())
        ->and($project->description)->toBe('kept');
});

test('a merged main address leaves the contact with a flagged main address', function (): void {
    $kept = Address::factory()->create([
        'contact_id' => $this->main->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_main_address' => false,
    ]);
    $merged = $this->main->refresh()->main_address_id;

    MergeRecords::make([
        'model_type' => morph_alias(Address::class),
        'main_record' => ['id' => $kept->getKey(), 'columns' => []],
        'merge_records' => [['id' => $merged, 'columns' => []]],
    ])
        ->validate()
        ->execute();

    expect($this->main->refresh()->main_address_id)->toBe($kept->getKey())
        ->and($kept->refresh()->is_main_address)->toBeTrue();
});

test('the kept contact takes over the tenants of the merged one', function (): void {
    $shared = $this->dbTenant->getKey();
    $other = Tenant::factory()->create()->getKey();
    $this->main->tenants()->sync([$shared]);
    $this->merge->tenants()->sync([$shared, $other]);

    ($this->mergeContacts)();

    expect($this->main->tenants()->pluck('tenants.id')->sort()->values()->all())->toBe([$shared, $other]);
});
