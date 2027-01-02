<div
    x-data="{
        init() {
            // keep unsaved cross sellings when coming back from another tab
            if (!isEditing) {
                $wire.productCrossSellings = null;
            }
        },
        pushProduct: function (product, index) {
            $wire.productCrossSellings[index].products.push(product);
        },
    }"
    x-effect="
        $wire.productCrossSellings === null && $wire.getProductCrossSellings()
    "
    class="space-y-5"
>
    <div style="display: none">
        <div id="select">
            <x-select.styled
                :label="__('Assign product')"
                x-on:select="
                    pushProduct(
                        $event.detail.select,
                        $el.closest('[data-index]').getAttribute('data-index'),
                    );
                    clear();
                "
                class="pb-4"
                select="label:name|value:id|description:product_number"
                unfiltered
                :request="[
                    'url' => route('search', \FluxErp\Models\Product::class),
                    'params' => [
                        'fields' => [
                            'id',
                            'product_number',
                            'name',
                        ],
                    ],
                ]"
            />
        </div>
    </div>
    <template
        x-for="(productCrossSelling, index) in $wire.productCrossSellings ?? []"
    >
        <x-card>
            <x-slot:header>
                <div class="flex w-full justify-between">
                    <span x-text="productCrossSelling.name"></span>
                </div>
            </x-slot:header>
            <div class="flex flex-col gap-4">
                <x-input
                    x-bind:readonly="!isEditing"
                    x-model="productCrossSelling.name"
                    :label="__('Name')"
                />
                <x-toggle
                    x-bind:readonly="!isEditing"
                    x-model="productCrossSelling.is_active"
                    :label="__('Active')"
                />
            </div>
            <x-slot:footer>
                <div
                    x-bind:data-index="index"
                    class="flex flex-col gap-4 pb-4"
                    x-cloak
                    x-show="isEditing"
                    x-transition
                >
                    <x-button
                        color="indigo"
                        :text="__('Add product')"
                        x-on:click="
                            $el.parentNode.appendChild(
                                document.getElementById('select'),
                            )
                        "
                    />
                </div>
                <div class="flex flex-col gap-1.5">
                    <template
                        x-for="
                            (product, productIndex) in
                            productCrossSelling.products
                        "
                    >
                        <div
                            class="grid grid-cols-3 text-sm font-medium text-gray-700 dark:text-gray-400"
                        >
                            <div class="flex items-center gap-1.5">
                                <div
                                    class="dark:border-secondary-500 inline-flex h-8 w-8 shrink-0 items-center justify-center overflow-hidden rounded-full border border-gray-200 text-sm"
                                >
                                    <img
                                        class="shrink-0 object-cover object-center"
                                        x-bind:src="
                                            product.avatar_url ?? product.src
                                        "
                                    />
                                </div>
                                <span x-text="product.product_number"></span>
                            </div>
                            <span x-text="product.name"></span>
                            <div
                                x-show="
                                    productCrossSelling.products.length > 1 &&
                                    isEditing
                                "
                                x-transition
                            >
                                <x-button.circle
                                    icon="trash"
                                    color="red"
                                    x-on:click="
                                        productCrossSelling.products.splice(
                                            productIndex,
                                            1,
                                        )
                                    "
                                />
                            </div>
                        </div>
                    </template>
                </div>
            </x-slot:footer>
            <x-slot:header>
                <div x-show="isEditing" x-cloak x-transition>
                    <x-button
                        color="red"
                        x-on:click="$wire.productCrossSellings.splice(index, 1)"
                    >
                        {{ __('Delete') }}
                    </x-button>
                </div>
            </x-slot:header>
        </x-card>
    </template>
    <div class="flex w-full justify-center">
        <x-button
            color="indigo"
            x-on:click="isEditing = true; $wire.productCrossSellings.push({'name': '{{ __('New Cross Selling') }}', 'is_active': true, 'is_new': true, 'products': []})"
        >
            {{ __('Add product cross selling') }}
        </x-button>
    </div>
</div>
