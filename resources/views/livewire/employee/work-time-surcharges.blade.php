<div class="flex flex-col gap-4">
    <div class="w-48">
        <x-input type="month" wire:model.live="month" :label="__('Month')" />
    </div>

    <x-table
        :headers="[
            ['index' => 'name', 'label' => __('Surcharge')],
            ['index' => 'code', 'label' => __('Wage Type Code')],
            ['index' => 'percentage', 'label' => __('Percentage')],
            ['index' => 'is_tax_free', 'label' => __('Tax Free')],
            ['index' => 'hours', 'label' => __('Hours')],
        ]"
        :rows="$this->summary"
        striped
    />
</div>
