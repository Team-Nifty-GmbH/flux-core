<?php

use FluxErp\Models\Address;
use FluxErp\Models\Category;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Product;
use FluxErp\Traits\Model\HasParentMorphClass;

beforeEach(function (): void {
    grantModelPermissions($this->user);
});

test('search controller returns soft deleted record when selected', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $address->delete();

    $this->assertSoftDeleted($address);

    $response = $this->post(
        route('search', Address::class),
        ['selected' => [$address->getKey()]]
    );

    $response->assertOk();
    $response->assertJsonCount(1);
    $response->assertJsonFragment(['id' => $address->getKey()]);
});

test('search controller returns multiple selected records including soft deleted', function (): void {
    $contact = Contact::factory()->create();

    $activeAddress = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $softDeletedAddress = Address::factory()->create([
        'contact_id' => $contact->getKey(),
    ]);

    $softDeletedAddress->delete();

    $this->assertSoftDeleted($softDeletedAddress);

    $response = $this->post(
        route('search', Address::class),
        ['selected' => [$activeAddress->getKey(), $softDeletedAddress->getKey()]]
    );

    $response->assertOk();
    $response->assertJsonCount(2);
    $response->assertJsonFragment(['id' => $activeAddress->getKey()]);
    $response->assertJsonFragment(['id' => $softDeletedAddress->getKey()]);
});

test('search controller maps response keys to the requested mapping', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'recipient@example.com',
        'is_main_address' => true,
    ]);

    $response = $this->get(route('search', Address::class) . '?' . http_build_query([
        'search' => 'recipient@example.com',
        'searchFields' => ['email_primary', 'name'],
        'fields' => ['email_primary'],
        'mapping' => ['value' => 'email_primary', 'description' => 'label'],
    ]));

    $response->assertOk();

    $item = collect($response->json())->firstWhere('value', 'recipient@example.com');

    expect($item)->not->toBeNull()
        ->and(data_get($item, 'description'))->toBe($address->getLabel());
});

test('search controller strips markup from the strings it returns', function (): void {
    $product = Product::factory()->create([
        'name' => 'Widget',
        'description' => '<p style="text-align: left;">Erste Zeile&nbsp;&amp; mehr</p><p>zweite</p>',
    ]);

    $response = $this->post(
        route('search', Product::class),
        ['selected' => [$product->getKey()]]
    );

    $response->assertOk();

    $description = data_get($response->json(), '0.description');

    expect($description)->not->toContain('<')
        ->and($description)->not->toContain('&amp;')
        ->and($description)->toContain('Erste Zeile')
        ->and($description)->toContain('& mehr');
});

test('search controller shortens a long string and keeps the image url whole', function (): void {
    $product = Product::factory()->create([
        'description' => str_repeat('sehr lange beschreibung ', 40),
    ]);

    $response = $this->post(
        route('search', Product::class),
        ['selected' => [$product->getKey()]]
    );

    $response->assertOk();

    $result = data_get($response->json(), '0');

    expect(mb_strlen(data_get($result, 'description')))->toBeLessThanOrEqual(104)
        ->and(data_get($result, 'description'))->toEndWith('...')
        ->and(data_get($result, 'image'))->toBe($product->getAvatarUrl());
});

test('search controller strips markup below the top level', function (): void {
    $product = Product::factory()->create([
        'description' => '<p>Nested markup</p>',
    ]);

    $response = $this->post(
        route('search', Product::class),
        [
            'selected' => [$product->getKey()],
            'mapping' => ['meta.text' => 'description'],
        ]
    );

    $response->assertOk();

    expect(data_get($response->json(), '0.meta.text'))->toBe('Nested markup');
});

test('search controller strips markup that was mapped onto the image key', function (): void {
    $product = Product::factory()->create([
        'description' => '<p>Mapped markup</p>',
    ]);

    $response = $this->post(
        route('search', Product::class),
        [
            'selected' => [$product->getKey()],
            'mapping' => ['image' => 'description'],
        ]
    );

    $response->assertOk();

    expect(data_get($response->json(), '0.image'))->toBe('Mapped markup');
});

test('search controller leaves a link in a requested field whole', function (): void {
    $contact = Contact::factory()->create();
    $url = 'https://example.com/' . str_repeat('a-very-long-path-segment/', 8);
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
        'url' => $url,
    ]);

    $response = $this->post(
        route('search', Address::class),
        [
            'selected' => [$address->getKey()],
            'fields' => ['url'],
        ]
    );

    $response->assertOk();

    expect(data_get($response->json(), '0.url'))->toBe($url);
});

test('search controller returns the selected value from the rows matching the request constraints', function (): void {
    $contact = Contact::factory()->create();
    Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => false,
    ]);
    $mainAddress = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $response = $this->post(
        route('search', Address::class),
        [
            'selected' => $contact->getKey(),
            'option-value' => 'contact_id',
            'where' => [['is_main_address', '=', true]],
        ]
    );

    $response->assertOk();
    $response->assertJsonCount(1);
    $response->assertJsonFragment(['id' => $mainAddress->getKey()]);
});

test('search controller still returns a selected value outside the request constraints', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => false,
    ]);

    $response = $this->post(
        route('search', Address::class),
        [
            'selected' => [$address->getKey()],
            'where' => [['is_main_address', '=', true]],
        ]
    );

    $response->assertOk();
    $response->assertJsonCount(1);
    $response->assertJsonFragment(['id' => $address->getKey()]);
});

test('search controller returns a contact bank connection without balance', function (): void {
    $bankConnection = ContactBankConnection::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'balance' => null,
    ]);

    $response = $this->post(
        route('search', ContactBankConnection::class),
        ['selected' => [$bankConnection->getKey()]]
    );

    $response->assertOk();
    $response->assertJsonCount(1);
    $response->assertJsonFragment(['id' => $bankConnection->getKey(), 'description' => null]);
});

test('category search returns more than ten rows without a limit', function (): void {
    $categories = Category::factory()->count(12)->create([
        'model_type' => morph_alias(Product::class),
    ]);

    $response = $this->post(route('search', Category::class), [
        'where' => [['model_type', '=', morph_alias(Product::class)]],
    ]);

    $response->assertOk();

    expect(array_column($response->json(), 'id'))
        ->toBe($categories->modelKeys());
});

test('category search returns more than ten rows without a limit for a customized category', function (string $model): void {
    $customized = new class() extends Category
    {
        use HasParentMorphClass;

        protected $table = 'categories';
    };

    $this->app->bind(Category::class, $customized::class);

    $categories = Category::factory()->count(12)->create([
        'model_type' => morph_alias(Product::class),
    ]);

    $response = $this->post(route('search', $model), [
        'where' => [['model_type', '=', morph_alias(Product::class)]],
    ]);

    $response->assertOk();

    expect(resolve_static(Category::class, 'class'))->toBe($customized::class)
        ->and(array_column($response->json(), 'id'))->toBe($categories->modelKeys());
})->with([
    'class name' => Category::class,
    'partial class name' => 'Models/Category',
]);

test('category search respects a requested limit', function (): void {
    Category::factory()->count(12)->create([
        'model_type' => morph_alias(Product::class),
    ]);

    $this->post(route('search', Category::class), [
        'limit' => 5,
        'where' => [['model_type', '=', morph_alias(Product::class)]],
    ])
        ->assertOk()
        ->assertJsonCount(5);
});

test('search of other models still returns ten rows without a limit', function (): void {
    Product::factory()->count(12)->create();

    $this->post(route('search', Product::class))
        ->assertOk()
        ->assertJsonCount(10);
});
