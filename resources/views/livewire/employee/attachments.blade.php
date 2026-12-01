<div>
    @if ($hasPrintLayouts)
        {{ $this->renderCreateDocumentsModal() }}
        <div class="mb-4 flex flex-col gap-4 md:flex-row md:items-start">
            <x-button
                color="indigo"
                icon="document-plus"
                :text="__('Create Documents')"
                wire:click="openCreateDocumentsModal()"
            />
            <div class="md:w-72">
                <livewire:employee.signature-link-generator
                    lazy
                    :model-id="$modelId"
                />
            </div>
        </div>
    @endif

    @include('flux::livewire.folder-tree')
</div>
