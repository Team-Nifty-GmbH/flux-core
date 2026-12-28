@props([
    'supportsDocumentPreview' => false,
])
@if ($supportsDocumentPreview)
    <div>
        <x-modal
            id="preview-{{ strtolower($this->getId()) }}"
            size="6xl"
            :title="__('Preview')"
            x-on:close="
                $el.querySelector('iframe').src =
                    'data:text/html;charset=utf-8,%3Chtml%3E%3Cbody%3E%3C%2Fbody%3E%3C%2Fhtml%3E'
            "
        >
            <iframe
                id="preview-iframe"
                title="{{ __('Preview') }}"
                src="data:text/html;charset=utf-8,%3Chtml%3E%3Cbody%3E%3C%2Fbody%3E%3C%2Fhtml%3E"
                loading="lazy"
                class="min-h-screen w-full"
            ></iframe>
            <x-slot:footer>
                <x-button
                    color="secondary"
                    light
                    flat
                    :text="__('Cancel')"
                    x-on:click="$tsui.close.modal('preview-{{ strtolower($this->getId()) }}')"
                />
                @stack('create-documents-preview-modal-footer')
                <x-button
                    color="indigo"
                    :text="__('Download')"
                    wire:click="downloadPreview()"
                    loading="downloadPreview()"
                />
            </x-slot:footer>
        </x-modal>
    </div>
@endif

@php
    $gridColumns = match ((int) $supportsDocumentPreview + (int) resolve_static(\FluxErp\Actions\MailMessage\SendMail::class, 'canPerformAction', [false])) {
        0 => 'grid-cols-3',
        1 => 'grid-cols-4',
        default => 'grid-cols-5',
    };
@endphp

<x-modal
    id="create-documents-{{ strtolower($this->getId()) }}"
    :title="__('Create Documents')"
    size="7xl"
>
    <div class="w-full overflow-hidden overflow-x-auto">
        <div class="{{ $gridColumns }} grid w-full gap-4 text-left text-sm">
            @canAction(\FluxErp\Actions\PrintJob\CreatePrintJob::class)
                @if ($printers ?? false)
                    <div
                        class="overflow-hidden font-bold text-ellipsis whitespace-nowrap"
                    >
                        {{ __('Print') }}
                    </div>
                @endif
            @endcanAction

            @canAction(\FluxErp\Actions\MailMessage\SendMail::class)
                <div
                    class="overflow-hidden font-bold text-ellipsis whitespace-nowrap"
                >
                    {{ __('Email') }}
                </div>
            @endcanAction
            <div
                class="overflow-hidden font-bold text-ellipsis whitespace-nowrap"
            >
                {{ __('Download') }}
            </div>
            @if ($supportsDocumentPreview)
                <div
                    class="overflow-hidden font-bold text-ellipsis whitespace-nowrap"
                >
                    {{ __('Preview') }}
                </div>
            @endif

            <div
                class="overflow-hidden font-bold text-ellipsis whitespace-nowrap"
            >
                {{ __('Force Create') }}
            </div>
        </div>
        <div class="w-full divide-y divide-slate-300 dark:divide-slate-700">
            <template x-for="printLayout in $wire.printLayouts">
                <div class="{{ $gridColumns }} grid w-full gap-4 py-2">
                    @canAction(\FluxErp\Actions\PrintJob\CreatePrintJob::class)
                        @if ($printers ?? false)
                            <div
                                class="flex items-center gap-1.5 overflow-hidden text-ellipsis whitespace-nowrap"
                                x-bind:class="
                                    printLayout.is_printable === false &&
                                    'invisible'
                                "
                            >
                                <x-checkbox
                                    wire:model="selectedPrintLayouts.print"
                                    x-bind:value="printLayout.layout"
                                    x-bind:checked="
                                        $wire.forcedPrintLayouts.print.includes(
                                            printLayout.layout,
                                        )
                                    "
                                    x-bind:disabled="
                                        $wire.forcedPrintLayouts.print.includes(
                                            printLayout.layout,
                                        )
                                    "
                                />
                                <span
                                    class="truncate"
                                    x-text="printLayout.label"
                                ></span>
                            </div>
                        @endif
                    @endcanAction

                    @canAction(\FluxErp\Actions\MailMessage\SendMail::class)
                        <div
                            class="flex items-center gap-1.5 overflow-hidden text-ellipsis whitespace-nowrap"
                        >
                            <x-checkbox
                                wire:model="selectedPrintLayouts.email"
                                x-bind:value="printLayout.layout"
                                x-bind:checked="
                                    $wire.forcedPrintLayouts.email.includes(
                                        printLayout.layout,
                                    )
                                "
                                x-bind:disabled="
                                    $wire.forcedPrintLayouts.email.includes(
                                        printLayout.layout,
                                    )
                                "
                            />
                            <span
                                class="truncate"
                                x-text="printLayout.label"
                            ></span>
                        </div>
                    @endcanAction
                    <div
                        class="flex items-center gap-1.5 overflow-hidden text-ellipsis whitespace-nowrap"
                    >
                        <x-checkbox
                            wire:model="selectedPrintLayouts.download"
                            x-bind:value="printLayout.layout"
                            x-bind:checked="
                                $wire.forcedPrintLayouts.download.includes(
                                    printLayout.layout,
                                )
                            "
                            x-bind:disabled="
                                $wire.forcedPrintLayouts.download.includes(
                                    printLayout.layout,
                                )
                            "
                        />
                        <span
                            class="truncate"
                            x-text="printLayout.label"
                        ></span>
                    </div>
                    @if ($supportsDocumentPreview)
                        <div
                            class="flex items-center gap-1.5 overflow-hidden text-ellipsis whitespace-nowrap"
                        >
                            <x-checkbox
                                wire:model="selectedPrintLayouts.preview"
                                x-bind:value="printLayout.layout"
                                x-bind:checked="
                                    $wire.forcedPrintLayouts.preview.includes(
                                        printLayout.layout,
                                    )
                                "
                                x-bind:disabled="
                                    $wire.forcedPrintLayouts.preview.includes(
                                        printLayout.layout,
                                    )
                                "
                            />
                            <span
                                class="truncate"
                                x-text="printLayout.label"
                            ></span>
                        </div>
                    @endif

                    <div
                        class="flex items-center gap-1.5 overflow-hidden text-ellipsis whitespace-nowrap"
                    >
                        <x-checkbox
                            wire:model="selectedPrintLayouts.force"
                            x-bind:value="printLayout.layout"
                            x-bind:checked="
                                $wire.forcedPrintLayouts.force.includes(
                                    printLayout.layout,
                                )
                            "
                            x-bind:disabled="
                                $wire.forcedPrintLayouts.force.includes(
                                    printLayout.layout,
                                )
                            "
                        />
                        <span
                            class="truncate"
                            x-text="printLayout.label"
                        ></span>
                    </div>
                </div>
            </template>
            @if ($printers ?? false)
                <div
                    class="flex flex-col gap-2 p-4"
                    x-collapse
                    x-cloak
                    x-show="$wire.selectedPrintLayouts.print.length > 0"
                >
                    <x-select.styled
                        :label="__('Printer')"
                        wire:model="printJobForm.printer_id"
                        x-on:select="
                            $tallstackuiSelect('print-job-size-{{ strtolower($this->getId()) }}').setOptions(
                                $event.detail.select.media_sizes,
                            )
                        "
                        select="label:name|value:id|description:location"
                        :options="$printers"
                    />
                    <div
                        x-cloak
                        x-show="$wire.printJobForm.printer_id"
                        x-collapse
                    >
                        <x-number
                            min="1"
                            step="1"
                            wire:model="printJobForm.quantity"
                            :label="__('Copies')"
                            class="w-full"
                        />
                    </div>
                    <div
                        id="print-job-size-{{ strtolower($this->getId()) }}"
                        x-cloak
                        x-show="$wire.printJobForm.printer_id"
                        x-collapse
                    >
                        <x-select.styled
                            :label="__('Size')"
                            wire:model="printJobForm.size"
                            :options="$mediaSizes"
                        />
                    </div>
                </div>
            @endif
        </div>
    </div>
    <x-slot:footer>
        <x-button
            color="secondary"
            light
            flat
            :text="__('Cancel')"
            x-on:click="$tsui.close.modal('create-documents-{{ strtolower($this->getId()) }}')"
        />
        @stack('create-documents-modal-footer')
        <x-button
            color="indigo"
            :text="__('Continue')"
            loading="createDocuments"
            x-on:click="$wire.createDocuments().then(() => { $tsui.close.modal('create-documents-{{ strtolower($this->getId()) }}'); });"
        />
    </x-slot:footer>
</x-modal>
