<x-modal
    :id="$documentTemplateForm->modalName()"
    :title="__('Document Template')"
    size="5xl"
>
    <div class="flex flex-col gap-4">
        <x-input wire:model="documentTemplateForm.name" :label="__('Name')" />
        <div x-cloak x-show="$wire.documentTemplateForm.id">
            <x-input
                :label="__('Model Type')"
                readonly
                x-bind:value="{{ \Illuminate\Support\Js::from(collect($modelTypes)->pluck('label', 'value')) }}[$wire.documentTemplateForm.model_type] ?? $wire.documentTemplateForm.model_type"
            />
        </div>
        <div x-cloak x-show="!$wire.documentTemplateForm.id">
            <x-select.styled
                wire:model.live="documentTemplateForm.model_type"
                :label="__('Model Type')"
                :options="$modelTypes"
            />
        </div>
        <x-toggle
            wire:model="documentTemplateForm.is_signable"
            :label="__('Can be signed')"
        />
        <x-toggle
            wire:model="documentTemplateForm.is_active"
            :label="__('Is Active')"
        />
        <x-flux::editor
            :id="$editorId"
            wire:model="documentTemplateForm.html_body"
            scope="documentTemplate"
            :label="__('Content')"
            :blade-variables="\FluxErp\Facades\Editor::getTranslatedVariables()"
        />
    </div>
    <x-slot:footer>
        <x-button
            color="secondary"
            light
            flat
            :text="__('Cancel')"
            x-on:click="$tsui.close.modal('{{ $documentTemplateForm->modalName() }}')"
        />
        <x-button
            color="indigo"
            :text="__('Save')"
            x-on:click="$wire.save().then((success) => { if(success) $tsui.close.modal('{{ $documentTemplateForm->modalName() }}')})"
        />
    </x-slot:footer>
</x-modal>
