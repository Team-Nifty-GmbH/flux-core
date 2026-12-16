<x-modal id="edit-role-users-modal">
    <div class="flex flex-col gap-1.5">
        @foreach ($users as $user)
            <div class="flex">
                <div class="flex-1 font-medium">{{ $user['name'] }}</div>
                <div class="">
                    <x-checkbox
                        wire:model="roleForm.users"
                        :value="$user['id']"
                    />
                </div>
            </div>
        @endforeach
    </div>
    <x-slot:footer>
        <x-button
            color="secondary"
            light
            flat
            :text="__('Cancel')"
            x-on:click="$tsui.close.modal('edit-role-users-modal')"
        />
        <x-button
            color="indigo"
            :text="__('Save')"
            x-on:click="
                $wire.save().then((success) => {
                    if (success) $tsui.close.modal('edit-role-users-modal');
                })
            "
        />
    </x-slot:footer>
</x-modal>

<x-modal id="edit-role-permissions-modal">
    <div class="flex flex-col gap-1.5">
        <x-input wire:model="roleForm.name" :label="__('Name')" />
        <div x-bind:class="{ 'pointer-events-none': $wire.roleForm.id }">
            <x-select.styled
                :label="__('Guard')"
                :disabled="$roleForm->id ?? false"
                wire:model="roleForm.guard_name"
                x-bind:readonly="$wire.roleForm.id"
                :options="$guards"
            />
        </div>
        <div x-show="$wire.roleForm.guard_name !== 'sanctum'" x-cloak>
            <x-toggle
                wire:model="roleForm.has_sanctum_mirror"
                :label="__('Also for API and AI')"
                :hint="__('Keeps a role of the same name for API and AI clients with the same permissions and users.')"
                x-on:change="
                    $wire.permissions = await $wire.getPermissionTree()
                "
            />
        </div>
        <div>
            <x-label :label="__('Permissions')" />
            <div x-show="$wire.roleForm.name !== 'Super Admin'" x-cloak>
                <x-flux::checkbox-tree
                    wire:model="roleForm.permissions"
                    selectable="true"
                    tree="$wire.permissions"
                    name-attribute="label"
                    :with-search="true"
                    :search-attributes="['path', 'label']"
                />
            </div>
        </div>
    </div>
    <x-slot:footer>
        <x-button
            color="secondary"
            light
            flat
            :text="__('Cancel')"
            x-on:click="$tsui.close.modal('edit-role-permissions-modal')"
        />
        <x-button
            color="indigo"
            :text="__('Save')"
            x-on:click="
                $wire.save().then((success) => {
                    if (success)
                        $tsui.close.modal('edit-role-permissions-modal');
                })
            "
        />
    </x-slot:footer>
</x-modal>
<x-modal
    id="create-role-from-template-modal"
    :title="__('Create role from template')"
>
    <div class="flex flex-col gap-1.5">
        <x-select.styled
            :label="__('Template')"
            wire:model.live="roleTemplate"
            :options="$roleTemplates"
        />
        <x-input :label="__('Name')" wire:model="roleTemplateName" />
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('The role is created once with the permissions of the template, also for API and AI. Afterwards it is yours to change.') }}
        </p>
    </div>
    <x-slot:footer>
        <x-button
            color="secondary"
            light
            flat
            :text="__('Cancel')"
            x-on:click="$tsui.close.modal('create-role-from-template-modal')"
        />
        <x-button
            color="indigo"
            :text="__('Create')"
            x-on:click="
                $wire.createFromTemplate().then((success) => {
                    if (success) {
                        $tsui.close.modal('create-role-from-template-modal');
                    }
                })
            "
        />
    </x-slot:footer>
</x-modal>
