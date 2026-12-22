<?php

use FluxErp\Livewire\Features\SearchBar;
use FluxErp\Models\Contact;
use FluxErp\Models\Order;
use FluxErp\Models\Permission;
use FluxErp\Settings\SearchSettings;
use FluxErp\Traits\Model\HasParentMorphClass;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Laravel\Scout\EngineManager;
use Livewire\Livewire;
use Meilisearch\Client;
use Meilisearch\Contracts\SearchQuery;
use Spatie\Permission\Models\Role;

test('renders successfully', function (): void {
    Livewire::test(SearchBar::class)
        ->assertOk();
});

test('searchable models exclude detail routes the user lacks permission for', function (): void {
    Permission::findOrCreate('orders.{id}.get', 'web');

    $component = Livewire::test(SearchBar::class)
        ->assertOk();

    expect($component->get('searchModel'))->not->toContain(Order::class);
    expect($component->get('modelLabels'))->not->toHaveKey(Order::class);
});

test('searchable models include detail routes the user has permission for', function (): void {
    $permission = Permission::findOrCreate('orders.{id}.get', 'web');
    $this->user->givePermissionTo($permission);

    $component = Livewire::test(SearchBar::class)
        ->assertOk();

    expect($component->get('searchModel'))->toContain(Order::class);
    expect($component->get('modelLabels'))->toHaveKey(Order::class);
});

test('searchable models include all detail routes for super admin', function (): void {
    Permission::findOrCreate('orders.{id}.get', 'web');
    $this->user->assignRole(Role::findOrCreate('Super Admin'));

    $component = Livewire::test(SearchBar::class)
        ->assertOk();

    expect($component->get('searchModel'))->toContain(Order::class);
    expect($component->get('modelLabels'))->toHaveKey(Order::class);
});

test('showDetail rejects models the user has no detail route permission for', function (): void {
    Permission::findOrCreate('orders.{id}.get', 'web');

    Livewire::test(SearchBar::class)
        ->call('showDetail', Order::class, 1)
        ->assertNoRedirect()
        ->assertToastNotification(type: 'error');
});

/**
 * Points Scout at a mocked Meilisearch client that answers one multi search, where the contacts
 * index finds $contactIds in that order.
 */
function fakeMeilisearchMultiSearch(int|array $contactIds, ?Closure $inspect = null): void
{
    config(['scout.driver' => 'meilisearch']);
    app(EngineManager::class)->forgetDrivers();

    $client = Mockery::mock(Client::class);
    $client->shouldNotReceive('index');
    $client->shouldReceive('multiSearch')
        ->once()
        ->andReturnUsing(function (array $queries) use ($inspect, $contactIds): array {
            $inspect && $inspect($queries);

            return [
                'results' => array_map(
                    fn (SearchQuery $query) => [
                        'indexUid' => $query->toArray()['indexUid'],
                        'hits' => $query->toArray()['indexUid'] === (new Contact())->searchableAs()
                            ? array_map(fn (int $id) => ['id' => $id], (array) $contactIds)
                            : [],
                    ],
                    $queries
                ),
            ];
        });

    app()->instance(Client::class, $client);
}

test('searches every model in one meilisearch request', function (): void {
    $this->user->assignRole(Role::findOrCreate('Super Admin'));
    $contact = Contact::factory()->create();
    SearchSettings::fake(['semantic_search_enabled' => false]);

    $models = [];
    fakeMeilisearchMultiSearch($contact->getKey(), function (array $queries) use (&$models): void {
        $models = $queries;
    });

    $component = Livewire::test(SearchBar::class)
        ->set('search', 'Patrick');

    expect($models)
        ->toHaveCount(count($component->get('searchModel')))
        ->and(data_get($component->get('return'), Contact::class . '.0.id'))
        ->toBe($contact->getKey());
});

test('embeds the query once and hands the vector to every index', function (): void {
    $this->user->assignRole(Role::findOrCreate('Super Admin'));
    $contact = Contact::factory()->create();
    SearchSettings::fake([
        'semantic_search_enabled' => true,
        'embedder_url' => 'https://embedder.test/v1/embeddings',
        'embedder_api_key' => null,
        'embedder_model' => 'test-embed',
        'semantic_ratio' => 0.5,
    ]);
    Http::fake(['embedder.test/*' => Http::response(['data' => [['embedding' => [0.1, 0.2]]]])]);

    $sent = [];
    fakeMeilisearchMultiSearch($contact->getKey(), function (array $queries) use (&$sent): void {
        $sent = array_map(fn (SearchQuery $query) => $query->toArray(), $queries);
    });

    Livewire::test(SearchBar::class)
        ->set('search', 'Patrick');

    Http::assertSentCount(1);
    expect($sent)->not->toBeEmpty()
        ->each(fn ($query) => $query
            ->toHaveKey('vector', [0.1, 0.2])
            ->toHaveKey('hybrid.embedder', 'default')
        );
});

test('falls back to keyword search when the embedder fails', function (): void {
    $this->user->assignRole(Role::findOrCreate('Super Admin'));
    $contact = Contact::factory()->create();
    SearchSettings::fake([
        'semantic_search_enabled' => true,
        'embedder_url' => 'https://embedder.test/v1/embeddings',
        'embedder_api_key' => null,
        'semantic_ratio' => 0.5,
    ]);
    Http::fake(['embedder.test/*' => Http::response([], 504)]);

    $sent = [];
    fakeMeilisearchMultiSearch($contact->getKey(), function (array $queries) use (&$sent): void {
        $sent = array_map(fn (SearchQuery $query) => $query->toArray(), $queries);
    });

    $component = Livewire::test(SearchBar::class)
        ->set('search', 'Patrick');

    expect($sent)->not->toBeEmpty()
        ->each(
            fn ($query) => $query->not->toHaveKey('hybrid')
                ->not->toHaveKey('vector')
        )
        ->and(data_get($component->get('return'), Contact::class . '.0.id'))
        ->toBe($contact->getKey());
});

test('retries keyword only when the hybrid search fails', function (): void {
    $this->user->assignRole(Role::findOrCreate('Super Admin'));
    $contact = Contact::factory()->create();
    SearchSettings::fake([
        'semantic_search_enabled' => true,
        'embedder_url' => 'https://embedder.test/v1/embeddings',
        'embedder_api_key' => null,
        'embedder_model' => 'test-embed',
        'semantic_ratio' => 0.5,
    ]);
    Http::fake(['embedder.test/*' => Http::response(['data' => [['embedding' => [0.1, 0.2]]]])]);

    config(['scout.driver' => 'meilisearch']);
    app(EngineManager::class)->forgetDrivers();

    $sent = [];
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('multiSearch')
        ->twice()
        ->andReturnUsing(function (array $queries) use (&$sent, $contact): array {
            $sent[] = array_map(fn (SearchQuery $query) => $query->toArray(), $queries);

            if (count($sent) === 1) {
                throw new ConnectException('timed out', new Request('POST', 'multi-search'));
            }

            return [
                'results' => array_map(
                    fn (SearchQuery $query) => [
                        'indexUid' => $query->toArray()['indexUid'],
                        'hits' => $query->toArray()['indexUid'] === (new Contact())->searchableAs()
                            ? [['id' => $contact->getKey()]]
                            : [],
                    ],
                    $queries
                ),
            ];
        });
    app()->instance(Client::class, $client);

    $component = Livewire::test(SearchBar::class)
        ->set('search', 'Patrick');

    expect($sent[0])->each(fn ($query) => $query->toHaveKey('hybrid'))
        ->and($sent[1])->each(
            fn ($query) => $query->not->toHaveKey('hybrid')
                ->not->toHaveKey('vector')
        )
        ->and(data_get($component->get('return'), Contact::class . '.0.id'))
        ->toBe($contact->getKey());
});

test('keeps the relevance order of the hits', function (): void {
    $this->user->assignRole(Role::findOrCreate('Super Admin'));
    SearchSettings::fake(['semantic_search_enabled' => false]);
    $older = Contact::factory()->create(['created_at' => now()->subYear()]);
    $newer = Contact::factory()->create();

    fakeMeilisearchMultiSearch([$older->getKey(), $newer->getKey()]);

    $component = Livewire::test(SearchBar::class)
        ->set('search', 'Patrick');

    expect(array_column(data_get($component->get('return'), Contact::class), 'id'))
        ->toBe([$older->getKey(), $newer->getKey()]);
});

test('asks every model with its own query vector for that vector', function (): void {
    $this->user->assignRole(Role::findOrCreate('Super Admin'));
    $contact = Contact::factory()->create();
    SearchSettings::fake([
        'semantic_search_enabled' => true,
        'embedder_url' => 'https://embedder.test/v1/embeddings',
        'embedder_api_key' => null,
        'embedder_model' => 'test-embed',
        'semantic_ratio' => 0.5,
    ]);
    Http::fake(['embedder.test/*' => Http::response(['data' => [['embedding' => [0.1, 0.2]]]])]);
    app()->bind(Contact::class, SearchBarOwnVectorContact::class);

    $sent = [];
    fakeMeilisearchMultiSearch($contact->getKey(), function (array $queries) use (&$sent): void {
        $sent = array_column(
            array_map(fn (SearchQuery $query) => $query->toArray(), $queries),
            'vector',
            'indexUid'
        );
    });

    Livewire::test(SearchBar::class)
        ->set('search', 'Patrick');

    $contactIndex = (new Contact())->searchableAs();

    Http::assertSentCount(1);
    expect($sent)
        ->toHaveKey($contactIndex, [0.9, 0.8])
        ->and(array_values(array_unique(array_map('json_encode', Arr::except($sent, $contactIndex)))))
        ->toBe([json_encode([0.1, 0.2])]);
});

class SearchBarOwnVectorContact extends Contact
{
    use HasParentMorphClass;

    protected $table = 'contacts';

    public static function scoutQueryVector(string $query): ?array
    {
        return [0.9, 0.8];
    }
}
