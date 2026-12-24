<x-modal
    id="edit-mail-folders"
    class="bg-gray-50 dark:bg-dark-800"
    :title="__('Mail Folder')"
    persistent
>
    <div
        class="grid grid-cols-2 gap-1.5"
        x-data="{
            setPurchaseInvoiceFolderSearch() {
                $tallstackuiSelect(
                    'mail-folder-purchase-invoice-mail-folder-id',
                ).mergeRequestParams({
                    where: [
                        ['mail_account_id', '=', $wire.mailAccount.id],
                        ['id', '!=', $wire.mailFolder.id],
                    ],
                });
            },
        }"
    >
        <x-card
            id="mail-folders"
            x-on:folder-tree-select="$wire.editMailFolder($event.detail.id).then(() => setPurchaseInvoiceFolderSearch())"
        >
            <x-flux::checkbox-tree
                tree="$wire.folders"
                name-attribute="name"
                children-attribute="children"
            >
                <x-slot:afterTree>
                    <x-button
                        loading="syncFolders"
                        class="w-full"
                        color="indigo"
                        :text="__('Sync folders')"
                        wire:click="syncFolders($wire.mailAccount.id)"
                    />
                </x-slot>
            </x-flux::checkbox-tree>
        </x-card>
        <div x-show="$wire.mailFolder.id" x-transition>
            <x-card>
                <div class="flex flex-col gap-1.5">
                    <x-input
                        wire:model="mailFolder.name"
                        :label="__('Name')"
                        :disabled="true"
                    />
                    <x-toggle
                        wire:model="mailFolder.can_create_purchase_invoice"
                        :label="__('Can Create Purchase Invoice')"
                    />
                    <div id="mail-folder-purchase-invoice-mail-folder-id">
                        <x-select.styled
                            wire:model="mailFolder.purchase_invoice_mail_folder_id"
                            :label="__('Move to after purchase invoice')"
                            :hint="__('The mail is moved on the mail server once its purchase invoice was created. Leave empty to keep it in this folder.')"
                            select="label:name|value:id"
                            unfiltered
                            :request="[
                                'url' => route('search', \FluxErp\Models\MailFolder::class),
                                'method' => 'POST',
                                'params' => [
                                    'searchFields' => ['name', 'slug'],
                                ],
                            ]"
                        />
                    </div>
                    <x-toggle
                        wire:model="mailFolder.can_create_ticket"
                        :label="__('Can Create Ticket')"
                    />
                    <x-toggle
                        wire:model="mailFolder.can_create_lead"
                        :label="__('Can Create Lead')"
                    />
                    <x-toggle
                        wire:model="mailFolder.is_active"
                        :label="__('Active')"
                    />
                    <x-toggle
                        wire:model="mailFolder.is_sent"
                        :label="__('Sent Folder')"
                    />
                </div>
                <x-slot:footer>
                    <x-button
                        loading="saveMailFolder"
                        color="indigo"
                        :text="__('Save')"
                        wire:click="saveMailFolder()"
                    />
                </x-slot>
            </x-card>
        </div>
    </div>
    <x-slot:footer>
        <x-button
            color="secondary"
            light
            :text="__('Close')"
            x-on:click="$tsui.close.modal('edit-mail-folders')"
        />
    </x-slot>
</x-modal>
<x-modal
    id="edit-mail-account"
    :title="__('Mail Account')"
    persistent
    x-on:open="$tsui.focus('mailAccount.name')"
>
    <div class="flex flex-col gap-1.5">
        <div x-cloak x-show="$wire.isSyncPaused">
            <x-alert
                color="red"
                :text="__('The login failed several times in a row, so the sync is paused. Check the credentials and save the account to resume it.')"
            />
        </div>
        <x-card>
            <div class="flex flex-col gap-1.5">
                <x-input
                    wire:model="mailAccount.name"
                    :label="__('Name')"
                />
                @if ($hasMultipleTenants)
                    <x-select.styled
                        :label="__('Tenant')"
                        wire:model="mailAccount.tenant_id"
                        select="label:name|value:id"
                        unfiltered
                        :request="[
                            'url' => route('search', \FluxErp\Models\Tenant::class),
                            'method' => 'POST',
                            'params' => [
                                'where' => [
                                    [
                                        'is_active',
                                        '=',
                                        true,
                                    ],
                                ],
                            ],
                        ]"
                    />
                @endif
            </div>
        </x-card>
        <x-card
            :header="__('Inbound Settings')"
            footer-classes="flex justify-end gap-1.5"
        >
            <div class="flex flex-col gap-1.5">
                <x-select.styled
                    :label="__('Protocol')"
                    wire:model="mailAccount.protocol"
                    :options="$this->protocolOptions"
                />
                <div class="flex items-end gap-1.5">
                    <div class="grow">
                        <x-input
                            x-bind:disabled="$wire.mailAccount.id"
                            x-on:blur="! $wire.mailAccount.id && $wire.discoverSettings(true)"
                            wire:model="mailAccount.email"
                            :label="__('Email')"
                        />
                    </div>
                    <x-button
                        loading="discoverSettings"
                        color="secondary"
                        light
                        icon="magnifying-glass"
                        :text="__('Discover settings')"
                        x-on:mousedown.prevent
                        x-on:click="$wire.discoverSettings(false)"
                    />
                </div>
                <div
                    x-cloak
                    x-show="@js($this->imapProtocols).includes($wire.mailAccount.protocol)"
                    class="flex flex-col gap-1.5"
                >
                    <x-input
                        wire:model="mailAccount.username"
                        :label="__('Username')"
                        :hint="__('Only needed when the login differs from the email address')"
                    />
                    <x-password
                        wire:model="mailAccount.password"
                        :label="__('Password')"
                    />
                    <x-input wire:model="mailAccount.host" :label="__('Host')" />
                    <x-number wire:model="mailAccount.port" :label="__('Port')" />
                    <x-select.styled
                        :label="__('Encryption')"
                        wire:model="mailAccount.encryption"
                        :options="[
                            ['value' => 'ssl', 'label' => __('SSL')],
                            ['value' => 'tls', 'label' => __('TLS')],
                        ]"
                    />
                    <x-checkbox
                        wire:model.boolean="mailAccount.has_valid_certificate"
                        :label="__('Validate Certificate')"
                    />
                    <x-checkbox
                        wire:model.boolean="mailAccount.has_o_auth"
                        :label="__('oAuth')"
                    />
                </div>
                @stack('mail-account-form-inbound-extra')
                <x-toggle
                    wire:model.boolean="mailAccount.has_auto_assign"
                    :label="__('Auto assign mails')"
                />
            </div>
            <x-slot:footer>
                @stack('mail-account-form-inbound-footer-actions')
                <x-button
                    loading
                    color="indigo"
                    :text="__('Test Connection')"
                    x-on:click="$wire.testConnection()"
                />
            </x-slot>
        </x-card>
        <x-card
            :header="__('Smtp Settings')"
            footer-classes="flex justify-end gap-1.5"
        >
            <div class="flex flex-col gap-1.5">
                <x-select.styled
                    :label="__('Service')"
                    wire:model="mailAccount.smtp_mailer"
                    :options="resolve_static(\FluxErp\Livewire\Forms\Settings\MailSettingsForm::class, 'mailerOptions')"
                />
                <x-input
                    wire:model="mailAccount.smtp_email"
                    :label="__('Email')"
                />
                <x-input
                    wire:model="mailAccount.smtp_from_name"
                    :label="__('From Name')"
                />
                <x-input
                    wire:model="mailAccount.smtp_reply_to"
                    :label="__('Reply-To')"
                />
                <x-input
                    wire:model="mailAccount.smtp_user"
                    :label="__('Smtp User')"
                />
                <x-password
                    wire:model="mailAccount.smtp_password"
                    :label="__('Password')"
                />
                <x-input
                    wire:model="mailAccount.smtp_host"
                    :label="__('Host')"
                />
                <x-number
                    wire:model="mailAccount.smtp_port"
                    :label="__('Port')"
                />
                <x-select.styled
                    :label="__('Encryption')"
                    wire:model="mailAccount.smtp_encryption"
                    :options="[
                        ['value' => 'ssl', 'label' => __('SSL')],
                        ['value' => 'tls', 'label' => __('TLS')],
                    ]"
                />
                <x-checkbox
                    wire:model.boolean="mailAccount.smtp_has_valid_certificate"
                    :label="__('Validate Certificate')"
                />
                @stack('mail-account-form-smtp-extra')
            </div>
            <x-slot:footer>
                @stack('mail-account-form-smtp-footer-actions')
                <x-button
                    color="secondary"
                    light
                    loading="sendTestMail"
                    :text="__('Send test mail')"
                    wire:flux-confirm.prompt="{{  __('Send test mail to') }}||{{  __('Cancel') }}|{{  __('Send') }}"
                    wire:click="sendTestMail($nuxbe.promptValue())"
                />
            </x-slot>
        </x-card>
    </div>
    <x-slot:footer>
        <x-button
            color="secondary"
            light
            flat
            :text="__('Cancel')"
            x-on:click="$tsui.close.modal('edit-mail-account')"
        />
        <x-button
            color="indigo"
            :text="__('Save')"
            x-on:click="$wire.save().then((success) => {if(success) {$tsui.close.modal('edit-mail-account');}})"
        />
    </x-slot>
</x-modal>
