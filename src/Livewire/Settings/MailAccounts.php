<?php

namespace FluxErp\Livewire\Settings;

use Exception;
use FluxErp\Actions\MailAccount\CreateMailAccount;
use FluxErp\Actions\MailAccount\DeleteMailAccount;
use FluxErp\Actions\MailAccount\DiscoverMailAccountSettings;
use FluxErp\Actions\MailAccount\UpdateMailAccount;
use FluxErp\Actions\MailFolder\UpdateMailFolder;
use FluxErp\Jobs\SyncMailAccountJob;
use FluxErp\Livewire\DataTables\MailAccountList;
use FluxErp\Livewire\Forms\MailAccountForm;
use FluxErp\Livewire\Forms\MailFolderForm;
use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use FluxErp\Models\Tenant;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use TeamNiftyGmbH\DataTable\Htmlables\DataTableButton;

class MailAccounts extends MailAccountList
{
    public array $folders = [];

    #[Locked]
    public bool $isSyncPaused = false;

    public MailAccountForm $mailAccount;

    public MailFolderForm $mailFolder;

    protected ?string $includeBefore = 'flux::livewire.settings.mail-accounts';

    protected function getTableActions(): array
    {
        return [
            DataTableButton::make()
                ->text(__('Create'))
                ->color('indigo')
                ->icon('plus')
                ->attributes([
                    'x-on:click' => '$wire.edit()',
                ])
                ->when(fn () => resolve_static(CreateMailAccount::class, 'canPerformAction', [false])),
        ];
    }

    protected function getRowActions(): array
    {
        return [
            DataTableButton::make()
                ->text(__('Edit'))
                ->color('indigo')
                ->icon('pencil')
                ->attributes([
                    'x-on:click' => '$wire.edit(record.id)',
                ])
                ->when(fn () => resolve_static(UpdateMailAccount::class, 'canPerformAction', [false])),
            DataTableButton::make()
                ->text(__('Edit Folders'))
                ->color('indigo')
                ->icon('pencil')
                ->attributes([
                    'x-on:click' => '$wire.editFolders(record.id)',
                ])
                ->when(fn () => resolve_static(UpdateMailFolder::class, 'canPerformAction', [false])),
            DataTableButton::make()
                ->text(__('Delete'))
                ->color('red')
                ->icon('trash')
                ->attributes([
                    'wire:flux-confirm.type.error' => __('wire:confirm.delete', ['model' => __('Mail Account')]),
                    'wire:click' => 'delete(record.id)',
                ])
                ->when(fn () => resolve_static(DeleteMailAccount::class, 'canPerformAction', [false])),
        ];
    }

    public function delete(int $id): bool
    {
        try {
            DeleteMailAccount::make(['id' => $id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->mailAccount);

            return false;
        }

        $this->loadData();

        return true;
    }

    #[Renderless]
    public function edit(MailAccount $mailAccount): void
    {
        if (
            ! $this->canPerform(
                $mailAccount->exists ? UpdateMailAccount::class : CreateMailAccount::class
            )
        ) {
            return;
        }

        $this->mailAccount->reset();
        $this->mailAccount->fill($mailAccount);
        $this->isSyncPaused = $mailAccount->isSyncPaused();

        $this->modalOpen('edit-mail-account');
    }

    #[Renderless]
    public function discoverSettings(bool $keepExistingSettings = false): void
    {
        if (
            ! $this->canPerform(
                $this->mailAccount->id ? UpdateMailAccount::class : CreateMailAccount::class
            )
        ) {
            return;
        }

        try {
            $settings = DiscoverMailAccountSettings::make(['email' => $this->mailAccount->email])
                ->validate()
                ->execute();
        } catch (ValidationException $e) {
            if (! $keepExistingSettings) {
                exception_to_notifications($e, $this);
            }

            return;
        }

        if (! $settings) {
            $this->toast()
                ->warning(__('No settings found, please enter them manually'))
                ->send();

            return;
        }

        $blocks = [
            'host' => ['host', 'port', 'encryption'],
            'smtp_host' => ['smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_user'],
        ];

        foreach ($blocks as $key => $fields) {
            if (! array_key_exists($key, $settings)
                || ($keepExistingSettings && filled($this->mailAccount->{$key}))
            ) {
                continue;
            }

            // Set the whole block, so a field the source left out does not keep a stale value.
            foreach ($fields as $field) {
                $this->mailAccount->{$field} = data_get($settings, $field);
            }
        }

        $this->toast()
            ->success(__('Settings found via :source', ['source' => data_get($settings, 'source')]))
            ->send();
    }

    #[Renderless]
    public function editFolders(MailAccount $mailAccount): void
    {
        if (! $this->canPerform(UpdateMailFolder::class)) {
            return;
        }

        $this->mailAccount->reset();
        $this->mailAccount->fill($mailAccount);

        $this->loadFolders();

        $this->modalOpen('edit-mail-folders');
    }

    #[Renderless]
    public function editMailFolder(MailFolder $mailFolder): void
    {
        if (! $this->canPerform(UpdateMailFolder::class)) {
            return;
        }

        $this->mailFolder->reset();
        $this->mailFolder->fill($mailFolder);
    }

    public function save(): bool
    {
        try {
            $this->mailAccount->save();
            $this->mailAccount->reset();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->mailAccount);

            return false;
        }

        $this->loadData();

        return true;
    }

    public function saveMailFolder(): void
    {
        try {
            $this->mailFolder->save();
            $this->mailFolder->reset();
            $this->loadFolders();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->mailFolder);
        }
    }

    #[Renderless]
    public function sendTestMail(?string $to = null): void
    {
        if (
            ! $this->canPerform(
                $this->mailAccount->id ? UpdateMailAccount::class : CreateMailAccount::class
            )
        ) {
            return;
        }

        try {
            if (! is_null($to)) {
                Validator::make(['to' => $to], ['to' => 'required|email'])
                    ->validate();
            }

            $this->mailAccount->sendTestMail($to);

            $this->toast()
                ->success(__('Test mail sent'))
                ->send();
        } catch (ValidationException|TransportExceptionInterface $e) {
            exception_to_notifications($e, $this);
        }
    }

    public function syncFolders(MailAccount $mailAccount): void
    {
        if (! $this->canPerform(UpdateMailFolder::class)) {
            return;
        }

        SyncMailAccountJob::dispatchSync($mailAccount, true);

        $this->editFolders($mailAccount);
    }

    #[Computed]
    public function protocolOptions(): array
    {
        $manager = app(MailDriverManager::class);
        $imapFamily = $manager->imapFamilyDriverNames();

        return array_map(
            fn (string $name) => [
                'value' => $name,
                'label' => in_array($name, $imapFamily, true)
                    ? Str::upper($name)
                    : __(Str::headline($name)),
            ],
            $manager->driverNames(),
        );
    }

    #[Computed]
    public function imapProtocols(): array
    {
        return app(MailDriverManager::class)->imapFamilyDriverNames();
    }

    #[Renderless]
    public function testConnection(): void
    {
        if (
            ! $this->canPerform(
                $this->mailAccount->id ? UpdateMailAccount::class : CreateMailAccount::class
            )
        ) {
            return;
        }

        try {
            $this->mailAccount->testConnection();

            $this->toast()
                ->success(__('Connection successful'))
                ->send();
        } catch (ValidationException|Exception $e) {
            exception_to_notifications($e, $this, form: $this->mailAccount);
        }
    }

    protected function canPerform(string $action): bool
    {
        try {
            resolve_static($action, 'canPerformAction');
        } catch (UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        return true;
    }

    protected function getViewData(): array
    {
        return array_merge(
            parent::getViewData(),
            [
                'hasMultipleTenants' => resolve_static(Tenant::class, 'query')
                    ->where('is_active', true)
                    ->count() > 1,
            ]
        );
    }

    protected function loadFolders(): void
    {
        $this->folders = resolve_static(MailFolder::class, 'familyTree')
            ->where('parent_id', null)
            ->where('mail_account_id', $this->mailAccount->id)
            ->get()
            ->toArray();
    }
}
