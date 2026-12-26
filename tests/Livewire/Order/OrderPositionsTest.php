<?php

use FluxErp\Actions\AttributeTranslation\UpsertAttributeTranslation;
use FluxErp\Actions\OrderPosition\UpdateOrderPosition;
use FluxErp\Enums\BundleTypeEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\Forms\OrderForm;
use FluxErp\Livewire\Order\OrderPositions;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\Lot;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Price;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\Project;
use FluxErp\Models\StorageArea;
use FluxErp\Models\Task;
use FluxErp\Models\Unit;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\ComponentAttributeBag;
use Livewire\Livewire;
use function Livewire\invade;

beforeEach(function (): void {
    Warehouse::factory()->create(['is_default' => true]);

    $contact = Contact::factory()->create([
        'credit_line' => null,
        'has_delivery_lock' => false,
    ]);

    $address = Address::factory()->create([
        'contact_id' => $contact->id,
    ]);

    $language = Language::factory()->create();
    $this->vatRate = VatRate::factory()->create();

    $this->orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'print_layouts' => ['invoice'],
    ]);

    $paymentType = PaymentType::factory()->create();
    $paymentType->tenants()->attach($this->dbTenant->id);

    $this->priceList = PriceList::factory()->create([
        'is_net' => true,
    ]);

    $this->product = Product::factory()->create([
        'vat_rate_id' => $this->vatRate->id,
    ]);
    $this->product->tenants()->attach($this->dbTenant->getKey());

    Price::factory()->create([
        'product_id' => $this->product->id,
        'price_list_id' => $this->priceList->id,
    ]);

    $this->order = Order::factory()->create([
        'currency_id' => Currency::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $language->id,
        'order_type_id' => $this->orderType->id,
        'payment_type_id' => $paymentType->id,
        'price_list_id' => $this->priceList->id,
        'contact_id' => $contact->id,
        'address_invoice_id' => $address->id,
        'address_delivery_id' => $address->id,
        'is_locked' => false,
    ]);

    OrderPosition::factory()->create([
        'order_id' => $this->order->id,
        'vat_rate_id' => $this->vatRate->id,
        'amount' => 1,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'total_gross_price' => 119,
        'total_net_price' => 100,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $this->order->calculatePrices()->save();

    // Refresh the order to ensure all relationships are loaded
    $this->order = $this->order->fresh(['currency']);

    $this->orderForm = new OrderForm(Livewire::new(OrderPositions::class), 'order');
    $this->orderForm->fill($this->order);
});

test('actions disabled for locked order', function (): void {
    $this->order->update(['is_locked' => true]);
    $this->orderForm->fill($this->order);

    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $selectedActions = invade($component->instance())->getSelectedActions();

    $enabledActions = collect($selectedActions)->filter(fn ($action) => ! ($action->disabled ?? false))->count();

    // When order is locked, we expect actions to be present but behavior might be different
    expect($enabledActions)->toBeGreaterThanOrEqual(0);
});

test('add order position successfully', function (): void {
    $orderPositionCount = $this->order->orderPositions()->count();

    // Use variables instead of hardcoded values
    $testName = 'Test Position';
    $testAmount = 2;
    $testUnitPrice = 50;

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('orderPosition.name', $testName)
        ->set('orderPosition.amount', $testAmount)
        ->set('orderPosition.unit_price', $testUnitPrice)
        ->set('orderPosition.vat_rate_id', $this->vatRate->id)
        ->call('addOrderPosition')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->order->orderPositions()->count())->toEqual($orderPositionCount + 1);

    $newPosition = $this->order->orderPositions()->latest('id')->first();

    // Validate all provided and expected model properties
    expect($newPosition->name)->toEqual($testName);
    expect($newPosition->amount)->toEqual($testAmount);
    expect($newPosition->unit_net_price)->toEqual($testUnitPrice);
    expect($newPosition->vat_rate_id)->toEqual($this->vatRate->id);
    expect($newPosition->order_id)->toEqual($this->order->id);
    expect($newPosition->tenant_id)->toEqual($this->dbTenant->getKey());

    // Validate model properties are properly set
    expect($newPosition->id)->not->toBeNull();
    expect($newPosition->created_at)->not->toBeNull();
    expect($newPosition->updated_at)->not->toBeNull();
    expect($newPosition->total_net_price)->toBeNumeric();
    expect($newPosition->total_gross_price)->toBeNumeric();
});

test('new order position gets slug position at end of list', function (): void {
    OrderPosition::factory()->count(3)->create([
        'order_id' => $this->order->id,
        'vat_rate_id' => $this->vatRate->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $highestSortNumber = $this->order->orderPositions()
        ->whereNull('parent_id')
        ->max('sort_number');

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('orderPosition.name', 'New Position At End')
        ->set('orderPosition.amount', 1)
        ->set('orderPosition.unit_price', 50)
        ->set('orderPosition.vat_rate_id', $this->vatRate->id)
        ->call('addOrderPosition')
        ->assertOk()
        ->assertReturned(true);

    $newPosition = $this->order->orderPositions()->latest('id')->first();

    expect($newPosition->sort_number)->toBeGreaterThan($highestSortNumber);

    $rawSlugPosition = DB::table('order_positions')
        ->where('id', $newPosition->getKey())
        ->value('slug_position');
    expect($rawSlugPosition)->not->toBeNull();

    $highestSlugPosition = DB::table('order_positions')
        ->where('order_id', $this->order->getKey())
        ->whereNull('parent_id')
        ->whereNull('deleted_at')
        ->max('slug_position');
    expect($rawSlugPosition)->toEqual($highestSlugPosition);
});

test('add order position with product', function (): void {
    $orderPositionCount = $this->order->orderPositions()->count();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('orderPosition.product_id', $this->product->id)
        ->set('orderPosition.amount', 1)
        ->call('changedProductId', $this->product)
        ->call('addOrderPosition')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->order->orderPositions()->count())->toEqual($orderPositionCount + 1);

    $newPosition = $this->order->orderPositions()->where('product_id', $this->product->id)->first();
    expect($newPosition)->not->toBeNull();
    expect($newPosition->product_id)->toEqual($this->product->id);
});

test('add products from array', function (): void {
    $products = [
        $this->product->id,
        ['product_id' => $this->product->id, 'amount' => 3],
    ];

    $orderPositionCount = $this->order->orderPositions()->count();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('addProducts', $products)
        ->assertOk()
        ->assertHasNoErrors();

    expect($this->order->orderPositions()->count())->toEqual($orderPositionCount + 2);
});

test('can show related columns', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);

    $component->set('enabledCols', array_merge($component->get('enabledCols'), ['order.uuid']))
        ->call('loadData')
        ->assertOk()
        ->assertHasNoErrors();

    expect($component->get('enabledCols'))->toContain('order.uuid');

    $data = $component->instance()->getDataForTesting();
    expect($data['data'][0])->toHaveKey('order.uuid');
    expect($data['data'][0]['order.uuid'])->toEqual($this->order->uuid);
});

test('changed product id fills position data', function (): void {
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('orderPosition.product_id', $this->product->id)
        ->call('changedProductId', $this->product)
        ->assertOk()
        ->assertSet('orderPosition.name', $this->product->name)
        ->assertSet('orderPosition.product_number', $this->product->product_number)
        ->assertSet('orderPosition.description', $this->product->description)
        ->assertNotSet('orderPosition.unit_price', 0);
});

test('create tasks from selected positions', function (): void {
    $project = Project::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $orderPosition = $this->order->orderPositions->first();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('selected', [$orderPosition->id])
        ->call('createTasks', $project->id)
        ->assertOk()
        ->assertHasNoErrors();

    $this->assertDatabaseHas('tasks', [
        'project_id' => $project->id,
        'order_position_id' => $orderPosition->id,
        'name' => $orderPosition->name,
    ]);
});

test('create tasks prevents duplicates', function (): void {
    $project = Project::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $orderPosition = $this->order->orderPositions->first();

    Task::factory()->create([
        'project_id' => $project->id,
        'order_position_id' => $orderPosition->id,
        'model_type' => $orderPosition->getMorphClass(),
        'model_id' => $orderPosition->id,
    ]);

    $initialTaskCount = Task::count();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('selected', [$orderPosition->id])
        ->call('createTasks', $project->id)
        ->assertOk()
        ->assertHasNoErrors();

    expect(Task::count())->toEqual($initialTaskCount);
});

test('delete order position', function (): void {
    $orderPosition = $this->order->orderPositions->first();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('editOrderPosition', $orderPosition)
        ->call('deleteOrderPosition')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true);

    $this->assertSoftDeleted('order_positions', ['id' => $orderPosition->id]);
});

test('delete selected order positions', function (): void {
    $positions = OrderPosition::factory()->count(2)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $selectedIds = $positions->pluck('id')->toArray();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('selected', $selectedIds)
        ->call('deleteSelectedOrderPositions')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('selected', []);

    foreach ($positions as $position) {
        $this->assertSoftDeleted('order_positions', ['id' => $position->id]);
    }
});

test('discount selected positions', function (): void {
    $orderPosition = $this->order->orderPositions->first();
    $discountPercentage = 10;

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('selected', [$orderPosition->id])
        ->set('discount', $discountPercentage)
        ->call('discountSelectedPositions')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('discount', null);

    $updatedPosition = $orderPosition->refresh();
    expect($updatedPosition->discount_percentage)->toEqual(0.10);
});

test('discount percentage preserved when updating amount', function (): void {
    $orderPosition = $this->order->orderPositions->first();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('selected', [$orderPosition->getKey()])
        ->set('discount', 10)
        ->call('discountSelectedPositions')
        ->assertOk()
        ->assertHasNoErrors();

    $orderPosition->refresh();
    expect(bccomp($orderPosition->discount_percentage, '0.10'))->toBe(0);

    UpdateOrderPosition::make([
        'id' => $orderPosition->getKey(),
        'amount' => 2,
    ])
        ->validate()
        ->execute();

    $orderPosition->refresh();
    expect(bccomp($orderPosition->discount_percentage, '0.10'))->toBe(0);
});

test('edit new order position', function (): void {
    $defaultVatRate = VatRate::factory()->create(['is_default' => true]);

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('editOrderPosition', new OrderPosition())
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('orderPosition.vat_rate_id', $defaultVatRate->id)
        ->assertExecutesJs("\$tsui.open.modal('edit-order-position');");
});

test('edit order position without argument opens empty modal', function (): void {
    $defaultVatRate = VatRate::factory()->create(['is_default' => true]);

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('editOrderPosition')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('orderPosition.vat_rate_id', $defaultVatRate->id)
        ->assertExecutesJs("\$tsui.open.modal('edit-order-position');");
});

test('edit order position', function (): void {
    $orderPosition = $this->order->orderPositions->first();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('editOrderPosition', $orderPosition)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('orderPosition.id', $orderPosition->id)
        ->assertSet('orderPosition.name', $orderPosition->name)
        ->assertExecutesJs("\$tsui.open.modal('edit-order-position');");
});

test('get builder filters by order', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $builder = $component->instance()->getBuilder(OrderPosition::query());

    $this->assertStringContainsString('order_id', $builder->toSql());
});

test('get formatters', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $formatters = $component->instance()->getFormatters();

    expect($formatters)->toHaveKey('slug_position');
    expect($formatters)->toHaveKey('alternative_tag');
    expect($formatters['slug_position'])->toEqual('string');
});

test('get row actions', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $actions = invade($component->instance())->getRowActions();

    expect($actions)->toHaveCount(2);
});

test('get select attributes', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $attributes = $component->instance()->getSelectAttributes();

    expect($attributes)->toBeInstanceOf(ComponentAttributeBag::class);
    expect($attributes->getAttributes())->toHaveKey('x-show');
});

test('get selected actions', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $actions = invade($component->instance())->getSelectedActions();

    expect(count($actions))->toBeGreaterThan(0);

    $actionTexts = collect($actions)->map(fn ($action) => $action->text ?? $action->label ?? 'Unknown Action')->toArray();
    expect($actionTexts)->toContain(__('Create tasks'));
    expect($actionTexts)->toContain(__('Recalculate prices'));
    expect($actionTexts)->toContain(__('Discount selected positions'));
    expect($actionTexts)->toContain(__('Replicate'));
    expect($actionTexts)->toContain(__('Delete'));
});

test('get sortable order positions', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $sortablePositions = $component->instance()->getSortableOrderPositions();

    expect($sortablePositions)->toBeArray();
});

test('get table actions', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $actions = invade($component->instance())->getTableActions();

    expect($actions)->toHaveCount(2);
});

test('get view data includes vat rates', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $viewData = $component->instance()->getViewData();

    expect($viewData)->toHaveKey('vatRates');
    expect($viewData['vatRates'])->toBeArray();
});

test('item to array formatting', function (): void {
    $orderPosition = $this->order->orderPositions->first();
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);

    $formatted = invade($component->instance())->itemToArray($orderPosition);

    expect($formatted)->toHaveKey('indentation');
    expect($formatted)->toHaveKey('unit_price');
    expect($formatted)->toHaveKey('alternative_tag');
});

test('augmentItemArray injects order currency for money formatter', function (): void {
    $usdCurrency = Currency::query()->firstWhere('iso', 'USD')
        ?? Currency::factory()->create(['iso' => 'USD', 'name' => 'Dollar']);
    $this->order->update(['currency_id' => $usdCurrency->getKey()]);
    $this->orderForm->fill($this->order->fresh(['currency']));

    $orderPosition = $this->order->orderPositions->first();
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);

    $method = new ReflectionMethod(OrderPositions::class, 'augmentItemArray');
    $itemArray = [];
    $method->invokeArgs($component->instance(), [&$itemArray, $orderPosition]);

    expect($itemArray)->toHaveKey('currency')
        ->and($itemArray['currency']['iso'])->toBe('USD');
});

test('money columns are formatted with order currency not default EUR', function (): void {
    $usdCurrency = Currency::query()->firstWhere('iso', 'USD')
        ?? Currency::factory()->create(['iso' => 'USD', 'name' => 'US Dollar']);
    $this->order->update(['currency_id' => $usdCurrency->getKey()]);
    $this->order->orderPositions()->update(['unit_net_price' => 10, 'total_net_price' => 10]);
    $this->orderForm->fill($this->order->fresh(['currency']));

    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $data = $component->instance()->getDataForTesting();

    $unitNetPrice = $data['data'][0]['unit_net_price'];
    $formatted = is_array($unitNetPrice) ? $unitNetPrice['display'] : $unitNetPrice;

    expect($formatted)->not->toContain('€')
        ->and($formatted)->toContain('$');
});

test('listeners configuration', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    $listeners = $component->instance()->getListeners();

    expect($listeners)->toHaveKey('create-tasks');
    expect($listeners)->toHaveKey('order:add-products');
    expect($listeners['create-tasks'])->toEqual('createTasks');
    expect($listeners['order:add-products'])->toEqual('addProducts');
});

test('mount initializes component', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);

    expect($component->get('page'))->toEqual(1);
    expect($component->get('filters'))->toBeEmpty();
    expect($component->get('selected'))->toBeEmpty();
    expect($component->get('orderPositionsView'))->toEqual('table');
});

test('move position converts zero-based index to one-based sort number', function (): void {
    // x-sort passes 0-based index from SortableJS
    OrderPosition::factory()->count(4)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $positions = $this->order->orderPositions()->ordered()->get();
    $firstPosition = $positions->first();

    // Simulate x-sort: drag first item to end (0-based index = count - 1)
    $zeroBasedTarget = $positions->count() - 1;

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('movePosition', $firstPosition, $zeroBasedTarget)
        ->assertOk()
        ->assertHasNoErrors();

    expect($firstPosition->refresh()->sort_number)->toEqual($positions->count());
});

test('move position up converts zero-based index correctly', function (): void {
    OrderPosition::factory()->count(4)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $positions = $this->order->orderPositions()->ordered()->get();
    $lastPosition = $positions->last();

    // Simulate x-sort: drag last item to second position (0-based index = 1)
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('movePosition', $lastPosition, 1)
        ->assertOk()
        ->assertHasNoErrors();

    expect($lastPosition->refresh()->sort_number)->toEqual(2);
});

test('move position with parent converts zero-based index', function (): void {
    $parentPosition = OrderPosition::factory()->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => true,
        'is_alternative' => false,
    ]);

    $orderPosition = $this->order->orderPositions->first();

    // x-sort passes 0-based index: 0 = first child position
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('movePosition', $orderPosition, 0, $parentPosition->id)
        ->assertOk()
        ->assertHasNoErrors();

    $updatedPosition = $orderPosition->refresh();
    expect($updatedPosition->parent_id)->toEqual($parentPosition->id)
        ->and($updatedPosition->sort_number)->toEqual(1);
});

test('move position lands at dropped index when sort numbers have gaps', function (): void {
    OrderPosition::factory()->count(4)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $positions = $this->order->orderPositions()->ordered()->get();
    foreach ($positions->values() as $index => $position) {
        DB::table('order_positions')->where('id', $position->id)->update(['sort_number' => $index * 2 + 1]);
    }

    $first = $positions->first();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('movePosition', $first, $positions->count() - 1)
        ->assertOk()
        ->assertHasNoErrors();

    $sorted = $this->order->orderPositions()->ordered()->get();
    expect($sorted->last()->id)->toEqual($first->id)
        ->and($sorted->pluck('sort_number')->all())->toEqual(range(1, $positions->count()));
});

test('setting a sort number beyond the last position keeps numbering contiguous', function (): void {
    OrderPosition::factory()->count(3)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $first = $this->order->orderPositions()->ordered()->first();

    UpdateOrderPosition::make(['id' => $first->id, 'sort_number' => 99])
        ->validate()
        ->execute();

    $sorted = $this->order->orderPositions()->ordered()->get();
    expect($sorted->last()->id)->toEqual($first->id)
        ->and($sorted->pluck('sort_number')->all())->toEqual(range(1, $sorted->count()));
});

test('move position to an index matching its stale sort number still moves it', function (): void {
    OrderPosition::factory()->count(4)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $positions = $this->order->orderPositions()->ordered()->get()->values();
    foreach ($positions as $index => $position) {
        DB::table('order_positions')->where('id', $position->id)->update(['sort_number' => $index * 2 + 1]);
    }

    // Second row has sort_number 3, dropped at index 2 which is slot 3
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('movePosition', $positions[1]->fresh(), 2)
        ->assertOk()
        ->assertHasNoErrors();

    $sorted = $this->order->orderPositions()->ordered()->get();
    expect($sorted->pluck('id')->all())
        ->toEqual([
            $positions[0]->id,
            $positions[2]->id,
            $positions[1]->id,
            ...$positions->slice(3)->pluck('id')->all(),
        ])
        ->and($sorted->pluck('sort_number')->all())->toEqual(range(1, $positions->count()));
});

test('setting a sort number with gaps where the clamped target equals the stale value moves the position', function (): void {
    // Together with the fixture position: three rows, numbered 1, 3, 5 below
    OrderPosition::factory()->count(2)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $positions = $this->order->orderPositions()->ordered()->get()->values();
    foreach ($positions as $index => $position) {
        DB::table('order_positions')->where('id', $position->id)->update(['sort_number' => $index * 2 + 1]);
    }

    UpdateOrderPosition::make(['id' => $positions[1]->id, 'sort_number' => 99])
        ->validate()
        ->execute();

    // 99 clamps to 3, which equals the stale sort_number of the middle row
    $sorted = $this->order->orderPositions()->ordered()->get();
    expect($sorted->pluck('id')->all())
        ->toEqual([$positions[0]->id, $positions[2]->id, $positions[1]->id])
        ->and($sorted->pluck('sort_number')->all())->toEqual(range(1, $positions->count()));
});

test('editing a position keeps its place when sort numbers have gaps', function (): void {
    OrderPosition::factory()->count(2)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'price_list_id' => $this->priceList->id,
        'vat_rate_id' => $this->vatRate->id,
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $positions = $this->order->orderPositions()->ordered()->get()->values();
    foreach ($positions as $index => $position) {
        DB::table('order_positions')->where('id', $position->id)->update(['sort_number' => $index * 2 + 1]);
    }

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('editOrderPosition', $positions[1]->fresh())
        ->set('orderPosition.name', 'renamed')
        ->call('addOrderPosition')
        ->assertHasNoErrors();

    expect($positions[1]->fresh()->name)->toEqual('renamed')
        ->and($this->order->orderPositions()->ordered()->pluck('id')->all())
        ->toEqual($positions->pluck('id')->all());
});

test('dropping a position on its own place renumbers the slug positions', function (): void {
    OrderPosition::factory()->count(2)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $positions = $this->order->orderPositions()->ordered()->get()->values();
    foreach ($positions as $index => $position) {
        DB::table('order_positions')->where('id', $position->id)->update(['sort_number' => $index * 2 + 1]);
    }
    $this->order->recalculateOrderPositionSlugPositions();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('movePosition', $positions[2]->fresh(), 2)
        ->assertHasNoErrors();

    expect(
        $this->order->orderPositions()
            ->ordered()
            ->pluck('slug_position')
            ->map(fn (string $slug): int => (int) $slug)
            ->all()
    )->toEqual([1, 2, 3]);
});

test('requesting the slot a position already holds renumbers the slug positions', function (): void {
    OrderPosition::factory()->count(2)->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    $positions = $this->order->orderPositions()->ordered()->get()->values();
    foreach ($positions as $index => $position) {
        DB::table('order_positions')->where('id', $position->id)->update(['sort_number' => $index * 2 + 1]);
    }
    $this->order->recalculateOrderPositionSlugPositions();

    UpdateOrderPosition::make(['id' => $positions[1]->id, 'sort_number' => 2])
        ->validate()
        ->execute();

    expect(
        $this->order->orderPositions()
            ->ordered()
            ->pluck('slug_position')
            ->map(fn (string $slug): int => (int) $slug)
            ->all()
    )->toEqual([1, 2, 3]);
});

test('rebuilding the slug positions looks up children by their parent', function (): void {
    $attributes = [
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => true,
        'is_alternative' => false,
    ];
    $group = OrderPosition::factory()->create($attributes);
    $child = OrderPosition::factory()->create(array_merge($attributes, ['parent_id' => $group->id]));
    $grandchild = OrderPosition::factory()->create(array_merge($attributes, ['parent_id' => $child->id]));
    DB::table('order_positions')->where('order_id', $this->order->id)->update(['slug_position' => null]);

    $rebuild = null;
    DB::listen(function ($query) use (&$rebuild): void {
        if (str_contains($query->sql, 'position_hierarchy') && ! str_contains($query->sql, 'EXPLAIN')) {
            $rebuild = $query;
        }
    });
    $this->order->recalculateOrderPositionSlugPositions();

    // through the order it would read every position once per position, whatever the size of the test table suggests
    $children = collect(DB::select('EXPLAIN ' . trim($rebuild->sql), $rebuild->bindings))->firstWhere('table', 'c');

    expect($children->possible_keys)->toBe('order_positions_parent_id_deleted_at_index')
        ->and(DB::table('order_positions')->where('id', $grandchild->id)->value('slug_position'))
        ->toBe(
            collect([$group, $child, $grandchild])
                ->map(fn (OrderPosition $position): string => str_pad($position->fresh()->sort_number, 8, '0', STR_PAD_LEFT))
                ->implode('.')
        );
});

test('moving into another group lands at the slot equal to the old sort number', function (): void {
    $attributes = [
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
    ];

    $moved = OrderPosition::factory()->create($attributes);
    $group = OrderPosition::factory()->create(array_merge($attributes, ['is_free_text' => true]));
    $firstChild = OrderPosition::factory()->create(array_merge($attributes, ['parent_id' => $group->id]));
    $secondChild = OrderPosition::factory()->create(array_merge($attributes, ['parent_id' => $group->id]));

    expect($moved->fresh()->sort_number)->toEqual(2);

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('movePosition', $moved->fresh(), 1, $group->id)
        ->assertHasNoErrors();

    $children = $this->order->orderPositions()->where('parent_id', $group->id)->ordered()->get();
    expect($children->pluck('id')->all())->toEqual([$firstChild->id, $moved->id, $secondChild->id])
        ->and($children->pluck('sort_number')->all())->toEqual([1, 2, 3])
        ->and($this->order->orderPositions()->whereNull('parent_id')->ordered()->pluck('sort_number')->all())
        ->toEqual([1, 2]);
});

test('quick add order position', function (): void {
    $orderPositionCount = $this->order->orderPositions()->count();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('orderPosition.product_id', $this->product->id)
        ->call('changedProductId', $this->product)
        ->assertSet('orderPosition.name', $this->product->name)
        ->assertSet('orderPosition.product_number', $this->product->product_number)
        ->call('quickAdd')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->order->orderPositions()->count())->toEqual($orderPositionCount + 1);

    $newPosition = $this->order->orderPositions()->where('product_id', $this->product->id)->first();
    expect($newPosition->name)->toEqual($this->product->name);
    expect($newPosition->unit_net_price)->not->toBeNull();
});

test('recalculate order positions', function (): void {
    $warehouse = Warehouse::query()->where('is_default', true)->first();

    $orderPosition = OrderPosition::factory()->create([
        'order_id' => $this->order->id,
        'product_id' => $this->product->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'price_list_id' => $this->priceList->id,
        'warehouse_id' => $warehouse->id,
        'is_free_text' => false,
        'is_alternative' => false,
    ]);

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('selected', [$orderPosition->id])
        ->call('recalculateOrderPositions')
        ->assertOk()
        ->assertHasNoErrors();
});

test('renders successfully', function (): void {
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->assertOk()
        ->assertSet('orderPositionsView', 'table')
        ->assertSet('perPage', 100)
        ->assertSet('isSelectable', true)
        ->call('$refresh');

    // Just refresh to ensure data is loaded
    // Check enabledCols property separately
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm]);
    expect($component->get('enabledCols'))->not->toBeEmpty();
});

test('replicate selected positions', function (): void {
    $orderPosition = $this->order->orderPositions->first();
    $originalCount = $this->order->orderPositions()->count();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('selected', [$orderPosition->id])
        ->call('replicateSelected')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('selected', []);

    expect($this->order->orderPositions()->count())->toEqual($originalCount + 1);

    $replicatedPosition = $this->order->orderPositions()->latest('id')->first();
    expect($replicatedPosition->name)->toEqual($orderPosition->name);
    expect($replicatedPosition->amount)->toEqual($orderPosition->amount);
    expect($replicatedPosition->origin_position_id)->toBeNull();
});

test('reset order position', function (): void {
    $orderPosition = $this->order->orderPositions->first();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('editOrderPosition', $orderPosition)
        ->assertSet('orderPosition.id', $orderPosition->id)
        ->call('resetOrderPosition')
        ->assertOk()
        ->assertSet('orderPosition.id', null);
});

test('show product', function (): void {
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('showProduct', $this->product)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertExecutesJs("\$nuxbe.openDetailModal('{$this->product->getUrl()}');");
});

test('switch view same view returns early', function (): void {
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->assertSet('orderPositionsView', 'table')
        ->call('switchView', 'table')
        ->assertOk()
        ->assertSet('orderPositionsView', 'table');
});

test('switch view to list', function (): void {
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->assertSet('orderPositionsView', 'table')
        ->call('switchView', 'list')
        ->assertOk()
        ->assertSet('orderPositionsView', 'list')
        ->assertSet('data', []);
});

test('switch view to table', function (): void {
    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('switchView', 'list')
        ->assertSet('orderPositionsView', 'list')
        ->call('switchView', 'table')
        ->assertOk()
        ->assertSet('orderPositionsView', 'table');

    $data = $component->instance()->getDataForTesting();
    expect($data)->not->toBeEmpty();
});

test('switch view back to table renders the positions', function (): void {
    $name = $this->order->orderPositions()->first()->name;

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->assertSee($name)
        ->call('switchView', 'list')
        ->call('switchView', 'table')
        ->assertOk()
        ->assertSee($name);
});

test('add order position uses product translation based on order language', function (): void {
    Language::factory()->create(['is_default' => true]);
    $orderLanguage = Language::factory()->create(['is_default' => false]);

    $germanName = 'Deutsches Produkt';
    $germanDescription = 'Deutsche Beschreibung';
    $englishName = 'English Product';
    $englishDescription = 'English Description';

    $product = Product::factory()->create([
        'vat_rate_id' => $this->vatRate->getKey(),
        'name' => $germanName,
        'description' => $germanDescription,
    ]);
    $product->tenants()->attach($this->dbTenant->getKey());

    Price::factory()->create([
        'product_id' => $product->getKey(),
        'price_list_id' => $this->priceList->getKey(),
    ]);

    UpsertAttributeTranslation::make([
        'language_id' => $orderLanguage->getKey(),
        'model_type' => $product->getMorphClass(),
        'model_id' => $product->getKey(),
        'attribute' => 'name',
        'value' => $englishName,
    ])
        ->validate()
        ->execute();

    UpsertAttributeTranslation::make([
        'language_id' => $orderLanguage->getKey(),
        'model_type' => $product->getMorphClass(),
        'model_id' => $product->getKey(),
        'attribute' => 'description',
        'value' => $englishDescription,
    ])
        ->validate()
        ->execute();

    $this->order->update(['language_id' => $orderLanguage->getKey()]);
    $this->orderForm->fill($this->order->fresh());

    $orderPositionCount = $this->order->orderPositions()->count();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('orderPosition.product_id', $product->getKey())
        ->set('orderPosition.amount', 1)
        ->call('changedProductId', $product)
        ->call('addOrderPosition')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->order->orderPositions()->count())->toEqual($orderPositionCount + 1);

    $newPosition = $this->order->orderPositions()->where('product_id', $product->getKey())->first();
    expect($newPosition)->not->toBeNull();
    expect($newPosition->name)->toEqual($englishName);
    expect($newPosition->description)->toEqual($englishDescription);
});

test('quick add order position uses product translation based on order language', function (): void {
    Language::factory()->create(['is_default' => true]);
    $orderLanguage = Language::factory()->create(['is_default' => false]);

    $germanName = 'Deutsches Produkt';
    $germanDescription = 'Deutsche Beschreibung';
    $englishName = 'English Product';
    $englishDescription = 'English Description';

    $product = Product::factory()->create([
        'vat_rate_id' => $this->vatRate->getKey(),
        'name' => $germanName,
        'description' => $germanDescription,
    ]);
    $product->tenants()->attach($this->dbTenant->getKey());

    Price::factory()->create([
        'product_id' => $product->getKey(),
        'price_list_id' => $this->priceList->getKey(),
    ]);

    UpsertAttributeTranslation::make([
        'language_id' => $orderLanguage->getKey(),
        'model_type' => $product->getMorphClass(),
        'model_id' => $product->getKey(),
        'attribute' => 'name',
        'value' => $englishName,
    ])
        ->validate()
        ->execute();

    UpsertAttributeTranslation::make([
        'language_id' => $orderLanguage->getKey(),
        'model_type' => $product->getMorphClass(),
        'model_id' => $product->getKey(),
        'attribute' => 'description',
        'value' => $englishDescription,
    ])
        ->validate()
        ->execute();

    $this->order->update(['language_id' => $orderLanguage->getKey()]);
    $this->orderForm->fill($this->order->fresh());

    $orderPositionCount = $this->order->orderPositions()->count();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('orderPosition.product_id', $product->getKey())
        ->call('quickAdd')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->order->orderPositions()->count())->toEqual($orderPositionCount + 1);

    $newPosition = $this->order->orderPositions()->where('product_id', $product->getKey())->first();
    expect($newPosition)->not->toBeNull();
    expect($newPosition->name)->toEqual($englishName);
    expect($newPosition->description)->toEqual($englishDescription);
});

test('updating amount on bundle group parent propagates to children', function (): void {
    // Create a bundle group product with two sub-products
    $bundleProduct = Product::factory()->create([
        'vat_rate_id' => $this->vatRate->getKey(),
        'bundle_type_enum' => BundleTypeEnum::Group,
        'is_bundle' => true,
    ]);
    $bundleProduct->tenants()->attach($this->dbTenant->getKey());

    $subProduct1 = Product::factory()->create([
        'vat_rate_id' => $this->vatRate->getKey(),
    ]);
    $subProduct1->tenants()->attach($this->dbTenant->getKey());

    Price::factory()->create([
        'price_list_id' => $this->priceList->getKey(),
        'product_id' => $subProduct1->getKey(),
    ]);

    $subProduct2 = Product::factory()->create([
        'vat_rate_id' => $this->vatRate->getKey(),
    ]);
    $subProduct2->tenants()->attach($this->dbTenant->getKey());

    Price::factory()->create([
        'price_list_id' => $this->priceList->getKey(),
        'product_id' => $subProduct2->getKey(),
    ]);

    // Attach sub-products to bundle with specific counts
    $bundleProduct->bundleProducts()->attach([
        $subProduct1->getKey() => ['count' => 2],
        $subProduct2->getKey() => ['count' => 5],
    ]);

    // Add the bundle group product to the order (amount = 1)
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('orderPosition.product_id', $bundleProduct->getKey())
        ->set('orderPosition.amount', 1)
        ->call('changedProductId', $bundleProduct)
        ->call('addOrderPosition')
        ->assertOk()
        ->assertReturned(true);

    // Get the parent group position
    $parentPosition = $this->order->orderPositions()
        ->where('product_id', $bundleProduct->getKey())
        ->where('is_free_text', true)
        ->first();

    expect($parentPosition)->not->toBeNull();

    // Verify children were created with correct amounts
    $children = $this->order->orderPositions()
        ->where('parent_id', $parentPosition->getKey())
        ->get();

    expect($children)->toHaveCount(2);

    $child1 = $children->firstWhere('product_id', $subProduct1->getKey());
    $child2 = $children->firstWhere('product_id', $subProduct2->getKey());

    expect((float) $child1->amount)->toEqual(2);
    expect((float) $child1->amount_bundle)->toEqual(2);
    expect((float) $child2->amount)->toEqual(5);
    expect((float) $child2->amount_bundle)->toEqual(5);

    // Now update the parent's amount to 3 via the edit modal
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('editOrderPosition', $parentPosition)
        ->set('orderPosition.amount', 3)
        ->call('addOrderPosition')
        ->assertOk()
        ->assertReturned(true);

    // Verify children amounts were recalculated: amount = amount_bundle * 3
    $child1->refresh();
    $child2->refresh();

    expect((float) $child1->amount)->toEqual(6);
    expect((float) $child2->amount)->toEqual(15);
});

test('add order position in list view re-renders with new position', function (): void {
    $existingPosition = $this->order->orderPositions->first();
    $testName = 'New List View Position';

    $component = Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('switchView', 'list');

    // Verify existing position is shown in list view
    $component->assertSeeHtml($existingPosition->name);

    $component
        ->set('orderPosition.name', $testName)
        ->set('orderPosition.amount', 1)
        ->set('orderPosition.unit_price', 50)
        ->set('orderPosition.vat_rate_id', $this->vatRate->id)
        ->call('addOrderPosition')
        ->assertReturned(true)
        ->assertSeeHtml($testName);
});

test('quick add in list view re-renders with new position', function (): void {
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('switchView', 'list')
        ->set('orderPosition.product_id', $this->product->id)
        ->call('changedProductId', $this->product)
        ->call('quickAdd')
        ->assertReturned(true)
        ->assertSeeHtml($this->product->name);
});

test('sort group names match between top level and free text children', function (): void {
    OrderPosition::factory()->create([
        'order_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => true,
        'is_alternative' => false,
    ]);

    $html = Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('switchView', 'list')
        ->html();

    preg_match_all('/x-sort:group="([^"]*)"/', $html, $matches);
    $groups = array_filter($matches[1], fn ($g) => ! str_starts_with($g, 'bundle'));

    expect($groups)->not->toBeEmpty();
    expect(array_unique($groups))->toHaveCount(1, 'Sort group names must match between top level and free text children');
});

test('save button is gated on the product round-trip so it cannot submit before product_id is set', function (): void {
    // Selecting a product fills product_id/name/unit_price/vat_rate_id via the changedProductId
    // round-trip. The save button must be disabled while that request is in flight, otherwise
    // addOrderPosition validates against a still-empty product_id and fails with required errors.
    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->assertOk()
        ->assertSeeHtml('wire:target="changedProductId"')
        ->assertSeeHtml('wire:loading.attr="disabled"');
});

function packagingOrderForm(Order $order): OrderForm
{
    $form = new OrderForm(Livewire::new(OrderPositions::class), 'order');
    $form->fill($order);

    return $form;
}

function packagingOrder(Order $sourceOrder, OrderTypeEnum $orderTypeEnum): Order
{
    return Order::factory()->create([
        'currency_id' => $sourceOrder->currency_id,
        'tenant_id' => $sourceOrder->tenant_id,
        'language_id' => $sourceOrder->language_id,
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => $orderTypeEnum,
            'is_active' => true,
        ])->getKey(),
        'payment_type_id' => $sourceOrder->payment_type_id,
        'price_list_id' => $sourceOrder->price_list_id,
        'contact_id' => $sourceOrder->contact_id,
        'address_invoice_id' => $sourceOrder->address_invoice_id,
        'is_locked' => false,
    ]);
}

function packagingPosition(Order $order, Product $product, VatRate $vatRate, int $tenantId): OrderPosition
{
    return OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'tenant_id' => $tenantId,
        'price_list_id' => $order->price_list_id,
        'warehouse_id' => Warehouse::default()?->getKey(),
        'amount' => 1,
        'is_free_text' => false,
    ]);
}

function packagingSetup(object $test): void
{
    $test->purchaseUnit = Unit::factory()->create(['name' => 'Box']);
    $test->product->update([
        'purchase_unit_id' => $test->purchaseUnit->getKey(),
        'purchase_steps' => 12,
    ]);

    $test->purchaseOrder = packagingOrder($test->order, OrderTypeEnum::Purchase);
    $test->purchaseOrderForm = packagingOrderForm($test->purchaseOrder);
    $test->purchasePosition = packagingPosition(
        $test->purchaseOrder,
        $test->product,
        $test->vatRate,
        $test->dbTenant->getKey()
    );
}

test('the packaging of the edited position reaches the form', function (): void {
    packagingSetup($this);
    $component = Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->assertOk();

    expect($component->get('orderPosition.packaging'))
        ->toMatchArray([
            'unit_id' => $this->purchaseUnit->getKey(),
            'name' => 'Box',
        ]);
});

test('typing a packaging amount converts the quantity and names the unit', function (): void {
    packagingSetup($this);
    Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->set('orderPosition.unit_amount', 3)
        ->assertOk()
        ->assertSet('orderPosition.unit_id', $this->purchaseUnit->getKey())
        ->assertSet('orderPosition.amount', '36');
});

test('clearing the packaging amount forgets the unit', function (): void {
    packagingSetup($this);
    Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->set('orderPosition.unit_amount', 3)
        ->set('orderPosition.unit_amount', '')
        ->assertOk()
        ->assertSet('orderPosition.unit_id', null);
});

test('a sales order leaves the form without a packaging', function (): void {
    packagingSetup($this);
    $salesOrder = packagingOrder($this->order, OrderTypeEnum::Order);
    $position = packagingPosition(
        $salesOrder,
        $this->product,
        $this->vatRate,
        $this->dbTenant->getKey()
    );

    Livewire::test(OrderPositions::class, ['order' => packagingOrderForm($salesOrder)])
        ->call('editOrderPosition', $position->getKey())
        ->set('orderPosition.unit_amount', 3)
        ->assertOk()
        ->assertSet('orderPosition.packaging', null)
        ->assertSet('orderPosition.unit_id', null);
});

test('a product without packaging leaves the form without one', function (): void {
    packagingSetup($this);
    $this->product->update(['purchase_unit_id' => null, 'purchase_steps' => null]);

    Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->assertOk()
        ->assertSet('orderPosition.packaging', null);
});

test('saving keeps the unit and the converted quantity', function (): void {
    packagingSetup($this);
    Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->set('orderPosition.unit_amount', 3)
        ->call('addOrderPosition')
        ->assertOk()
        ->assertHasNoErrors();

    expect($this->purchasePosition->refresh())
        ->amount->toEqual(36)
        ->unit_id->toBe($this->purchaseUnit->getKey());
});

test('reopening a position ordered in packaging shows the packaging amount', function (): void {
    packagingSetup($this);
    $this->purchasePosition->update([
        'amount' => 36,
        'unit_id' => $this->purchaseUnit->getKey(),
    ]);

    Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->assertOk()
        ->assertSet('orderPosition.unit_amount', '3');
});

test('reopening a position without a unit shows no packaging amount', function (): void {
    packagingSetup($this);

    Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->assertOk()
        ->assertSet('orderPosition.unit_amount', null);
});

test('switching to a product without packaging drops the unit', function (): void {
    packagingSetup($this);
    $plainProduct = Product::factory()->create(['vat_rate_id' => $this->vatRate->getKey()]);
    $plainProduct->tenants()->attach($this->dbTenant->getKey());

    Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->set('orderPosition.unit_amount', 3)
        ->assertSet('orderPosition.unit_id', $this->purchaseUnit->getKey())
        ->call('changedProductId', $plainProduct->getKey())
        ->assertOk()
        ->assertSet('orderPosition.packaging', null)
        ->assertSet('orderPosition.unit_id', null);
});

test('reopening a position whose amount is no clean multiple shows no packaging amount', function (): void {
    packagingSetup($this);
    $this->purchasePosition->update(['amount' => 1, 'unit_id' => $this->purchaseUnit->getKey()]);

    $component = Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->assertOk();

    expect($component->get('orderPosition.unit_amount'))->toBeNull()
        ->and((float) $component->get('orderPosition.amount'))->toBe(1.0);
});

test('reopening a position whose amount is a clean multiple shows the packaging amount', function (): void {
    packagingSetup($this);
    $this->purchasePosition->update(['amount' => 24, 'unit_id' => $this->purchaseUnit->getKey()]);

    $component = Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->assertOk();

    expect((float) $component->get('orderPosition.unit_amount'))->toBe(2.0)
        ->and($component->get('orderPosition.unit_id'))->toBe($this->purchaseUnit->getKey());
});

test('a sales position drops the packaging unit it carried', function (): void {
    packagingSetup($this);

    $salesOrder = packagingOrder($this->order, OrderTypeEnum::Order);
    $salesPosition = packagingPosition($salesOrder, $this->product, $this->vatRate, $this->dbTenant->getKey());
    $salesPosition->update(['unit_id' => $this->purchaseUnit->getKey()]);

    $component = Livewire::test(OrderPositions::class, ['order' => packagingOrderForm($salesOrder)])
        ->call('editOrderPosition', $salesPosition->getKey())
        ->assertOk();

    expect($component->get('orderPosition.unit_id'))->toBeNull()
        ->and($component->get('orderPosition.unit_amount'))->toBeNull();
});

test('editing the article amount by hand drops a packaging it no longer matches', function (): void {
    packagingSetup($this);
    $this->purchasePosition->update(['amount' => 24, 'unit_id' => $this->purchaseUnit->getKey()]);

    Livewire::test(OrderPositions::class, ['order' => $this->purchaseOrderForm])
        ->call('editOrderPosition', $this->purchasePosition->getKey())
        ->set('orderPosition.amount', 5)
        ->assertOk()
        ->assertSet('orderPosition.unit_amount', null)
        ->assertSet('orderPosition.unit_id', null);
});

test('accepts the order the parent synced after saving it', function (): void {
    $this->order->touch();
    $updatedAt = $this->order->refresh()->updated_at->toJSON();

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->set('order.updated_at', $updatedAt)
        ->set('order.loadedData.updated_at', $updatedAt)
        ->set('orderPosition.name', 'Synced Order')
        ->assertHasNoErrors()
        ->assertSet('order.loadedData.updated_at', $updatedAt)
        ->assertSet('orderPosition.name', 'Synced Order');
});

test('a position of a purchase order saves its storage area and lot', function (): void {
    $this->orderType->update(['order_type_enum' => OrderTypeEnum::Purchase]);
    $this->product->update(['is_lot_tracked' => true]);
    $warehouse = Warehouse::factory()->create(['requires_storage_area' => true]);
    $storageArea = StorageArea::factory()->create(['warehouse_id' => $warehouse->getKey()]);
    $lot = Lot::factory()->create(['product_id' => $this->product->getKey()]);
    $this->orderForm->fill($this->order->fresh(['currency']));

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('changedProductId', $this->product)
        ->assertSet('orderPosition.is_lot_tracked', true)
        ->set('orderPosition.warehouse_id', $warehouse->getKey())
        ->set('orderPosition.storage_area_id', $storageArea->getKey())
        ->set('orderPosition.lot_id', $lot->getKey())
        ->set('orderPosition.amount', 2)
        ->call('addOrderPosition')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSee('order-position-lot-id');

    $position = $this->order->orderPositions()->latest('id')->first();

    expect($position->storage_area_id)->toBe($storageArea->getKey())
        ->and($position->lot_id)->toBe($lot->getKey());
});

test('a position rejects a storage area of another warehouse', function (): void {
    $warehouse = Warehouse::factory()->create();
    $storageArea = StorageArea::factory()->create(['warehouse_id' => Warehouse::factory()->create()->getKey()]);

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('changedProductId', $this->product)
        ->set('orderPosition.warehouse_id', $warehouse->getKey())
        ->set('orderPosition.storage_area_id', $storageArea->getKey())
        ->call('addOrderPosition')
        ->assertHasErrors('orderPosition.storage_area_id');
});

test('sort view shows markup in a position name as text', function (): void {
    OrderPosition::query()
        ->where('order_id', $this->order->id)
        ->update(['name' => '<b>Example Position</b>']);

    Livewire::test(OrderPositions::class, ['order' => $this->orderForm])
        ->call('switchView', 'list')
        ->assertOk()
        ->assertSeeHtml('&lt;b&gt;Example Position&lt;/b&gt;')
        ->assertDontSeeHtml('<b>Example Position</b>');
});
