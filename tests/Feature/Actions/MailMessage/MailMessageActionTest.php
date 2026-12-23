<?php

use FluxErp\Actions\MailFolder\CreateMailFolder;
use FluxErp\Actions\MailMessage\CreateMailMessage;
use FluxErp\Models\MailAccount;
use FluxErp\Models\Order;
use Illuminate\Support\Facades\Exceptions;

beforeEach(function (): void {
    $this->mailAccount = MailAccount::factory()->create();
    $this->mailFolder = CreateMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'Inbox',
        'slug' => 'INBOX',
    ])->validate()->execute();
});

test('create mail message', function (): void {
    $message = CreateMailMessage::make([
        'mail_folder_id' => $this->mailFolder->getKey(),
        'mail_account_id' => $this->mailAccount->getKey(),
        'from' => 'test@example.com',
        'subject' => 'Test Email',
        'text_body' => 'Hello World',
        'communication_type_enum' => 'mail',
    ])->validate()->execute();

    expect($message)->subject->toBe('Test Email');
});

test('create mail message keeps the mail when the order search is unreachable', function (): void {
    Exceptions::fake();
    $this->mailAccount->update(['has_auto_assign' => true]);
    $order = new class() extends Order
    {
        public static function search($query = '', $callback = null): never
        {
            throw new RuntimeException('search engine unreachable');
        }
    };
    $this->app->bind(Order::class, $order::class);

    $message = CreateMailMessage::make([
        'mail_folder_id' => $this->mailFolder->getKey(),
        'mail_account_id' => $this->mailAccount->getKey(),
        'from' => 'test@example.com',
        'subject' => 'Test Email',
        'text_body' => 'Hello World',
        'communication_type_enum' => 'mail',
    ])->validate()->execute();

    expect($message->exists)->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'search engine unreachable');
});
