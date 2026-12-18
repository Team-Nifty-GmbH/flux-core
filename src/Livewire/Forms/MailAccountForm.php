<?php

namespace FluxErp\Livewire\Forms;

use FluxErp\Actions\MailAccount\CreateMailAccount;
use FluxErp\Actions\MailAccount\DeleteMailAccount;
use FluxErp\Actions\MailAccount\UpdateMailAccount;
use FluxErp\Mail\GenericMail;
use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\MailAccount;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use RuntimeException;

class MailAccountForm extends FluxForm
{
    public ?string $email = null;

    public ?string $encryption = 'ssl';

    public bool $has_valid_certificate = true;

    public ?string $host = null;

    #[Locked]
    public ?int $id = null;

    public bool $has_auto_assign = false;

    public bool $has_o_auth = false;

    public ?string $name = null;

    public ?string $password = null;

    public ?int $port = 993;

    public ?string $protocol = 'imap';

    public ?string $smtp_email = null;

    public ?string $smtp_encryption = null;

    public ?string $smtp_from_name = null;

    public bool $smtp_has_valid_certificate = true;

    public ?string $smtp_host = null;

    public ?string $smtp_mailer = 'smtp';

    public ?string $smtp_password = null;

    public ?int $smtp_port = 587;

    public ?string $smtp_reply_to = null;

    public ?string $smtp_user = null;

    public ?int $tenant_id = null;

    public ?string $username = null;

    public function save(): void
    {
        $this->smtp_email = $this->smtp_email ?: $this->email;

        parent::save();
    }

    #[Renderless]
    public function sendTestMail(?string $to = null): void
    {
        $to ??= auth()->user()->email;

        $mailAccount = app(MailAccount::class)->fill($this->toArray());
        $mailer = $mailAccount->mailer();

        $mailer->to($to)
            ->sendNow(
                GenericMail::make([
                    'subject' => __('Test mail'),
                    'html_body' => '<p>' . __('This is a test mail') . '</p>',
                ])
            );
    }

    public function testConnection(): void
    {
        $account = app(MailAccount::class)->fill($this->toArray());

        $driver = app(MailDriverManager::class)->driver($account->protocol);

        if (! $driver->testConnection($account)) {
            throw new RuntimeException(__('Connection failed'));
        }
    }

    protected function getActions(): array
    {
        return [
            'create' => CreateMailAccount::class,
            'update' => UpdateMailAccount::class,
            'delete' => DeleteMailAccount::class,
        ];
    }
}
