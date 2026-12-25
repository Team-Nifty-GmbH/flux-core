<?php

use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Listeners\MailMessage\CreateMailExecutedSubscriber;
use FluxErp\Livewire\Mail\Mail;
use FluxErp\Models\Communication;
use FluxErp\Models\MailAccount;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::actingAs($this->user)
        ->test(Mail::class)
        ->assertOk();
});

test('compose mail dispatches create event to edit mail', function (): void {
    Livewire::actingAs($this->user)
        ->test(Mail::class)
        ->call('composeMail')
        ->assertDispatchedTo('edit-mail', 'create', values: []);
});

function mailOfAccount(MailAccount $mailAccount): Communication
{
    return Communication::factory()->create([
        'communication_type_enum' => CommunicationTypeEnum::Mail,
        'mail_account_id' => $mailAccount->getKey(),
    ]);
}

test('show mail opens a mail of an assigned mail account', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $this->user->mailAccounts()->attach($mailAccount->getKey());
    $mail = mailOfAccount($mailAccount);

    Livewire::actingAs($this->user)
        ->test(Mail::class)
        ->call('showMail', $mail->getKey())
        ->assertOk()
        ->assertSet('mailMessage.id', $mail->getKey());
});

test('show mail ignores a mail of a mail account that is not assigned', function (): void {
    $mail = mailOfAccount(MailAccount::factory()->create());

    Livewire::actingAs($this->user)
        ->test(Mail::class)
        ->call('showMail', $mail->getKey())
        ->assertOk()
        ->assertSet('mailMessage.id', null);
});

test('create actions ignore a mail of a mail account that is not assigned', function (string $method): void {
    $mail = mailOfAccount(MailAccount::factory()->create());
    $this->mock(CreateMailExecutedSubscriber::class)->shouldNotReceive('findAddress');

    Livewire::actingAs($this->user)
        ->test(Mail::class)
        ->call($method, $mail->getKey())
        ->assertOk();
})->with(['createLead', 'createPurchaseInvoice', 'createTicket']);
