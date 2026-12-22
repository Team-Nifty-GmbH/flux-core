<?php

use FluxErp\Actions\Record\MergeRecords;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Project;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class MergeTestVisit extends Model
{
    public $timestamps = false;

    // A default of the model must never overwrite what is stored on a moved record.
    protected $attributes = ['note' => 'default'];

    protected $guarded = [];

    protected $table = 'merge_test_visits';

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

test('the model of a package follows as soon as it is in the morph map', function (): void {
    Schema::create('merge_test_visits', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('contact_id');
        $table->string('note')->nullable();
    });
    $map = Relation::morphMap();
    Relation::morphMap(['merge_test_visit' => MergeTestVisit::class]);

    try {
        $visit = MergeTestVisit::query()->create(['contact_id' => $this->merge->getKey(), 'note' => 'kept']);

        ($this->mergeContacts)();

        expect($visit->refresh()->contact_id)->toBe($this->main->getKey())
            ->and($visit->note)->toBe('kept');
    } finally {
        Relation::morphMap($map, false);
        Schema::dropIfExists('merge_test_visits');
    }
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
