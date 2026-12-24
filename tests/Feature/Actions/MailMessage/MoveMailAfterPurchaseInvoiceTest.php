<?php

use FluxErp\Actions\MailMessage\CreateMailMessage;
use FluxErp\Actions\MailMessage\CreatePurchaseInvoiceFromMail;
use FluxErp\Actions\MailMessage\MoveMailMessage;
use FluxErp\Contracts\MailSyncDriver;
use FluxErp\Contracts\MovesMailMessages;
use FluxErp\Listeners\MailMessage\CreateMailExecutedSubscriber;
use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\Communication;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use FluxErp\Models\PurchaseInvoice;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config(['queue.default' => 'sync']);

    $this->remote = new class() implements MailSyncDriver, MovesMailMessages
    {
        public ?Throwable $failure = null;

        public array $moves = [];

        public function moveMessage(Communication $message, MailFolder $target): ?string
        {
            $this->moves[] = [
                $message->getKey(),
                $target->getKey(),
                PurchaseInvoice::query()->count(),
            ];

            return $this->failure ? throw $this->failure : 'moved-uid';
        }

        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void {}

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    };
    $remote = $this->remote;
    app(MailDriverManager::class)->extend('recording', fn () => $remote);

    $this->mailAccount = MailAccount::factory()->create(['protocol' => 'recording']);
    $this->done = MailFolder::factory()->for($this->mailAccount)->create(['name' => 'Done']);
    $this->inbox = MailFolder::factory()->for($this->mailAccount)->create([
        'purchase_invoice_mail_folder_id' => $this->done->getKey(),
        'can_create_lead' => false,
        'can_create_purchase_invoice' => true,
        'can_create_ticket' => false,
    ]);
});

function invoicePdf(): string
{
    return "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
        . "2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
        . "3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 10 10]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
        . '% ' . Str::uuid();
}

/**
 * @param  array<string, string>  $attachments  file name => content
 */
function importMail(MailFolder $mailFolder, array $attachments): Communication
{
    Event::fake('action.executed: ' . CreateMailMessage::class);

    $action = CreateMailMessage::make([
        'mail_account_id' => $mailFolder->mail_account_id,
        'mail_folder_id' => $mailFolder->getKey(),
        'message_id' => '<' . Str::uuid() . '@supplier.test>',
        'message_uid' => 'inbox-uid',
        'from' => 'Supplier <invoice@supplier.test>',
        'to' => ['accounting@example.com'],
        'subject' => 'Invoice',
        'text_body' => 'Please find the invoice attached.',
        'communication_type_enum' => 'mail',
        'date' => now()->toDateTimeString(),
        'tags' => [],
    ]);
    $mail = $action->validate()->execute();

    foreach ($attachments as $fileName => $content) {
        $mail->addMediaFromString($content)->usingFileName($fileName)->toMediaCollection('attachments');
    }

    $mail->refresh();
    app(CreateMailExecutedSubscriber::class)->handle($action);

    return $mail->fresh();
}

test('moves the mail once its purchase invoice exists', function (): void {
    $mail = importMail($this->inbox, ['invoice.pdf' => invoicePdf()]);

    expect($this->remote->moves)->toBe([[$mail->getKey(), $this->done->getKey(), 1]])
        ->and($mail->mail_folder_id)->toBe($this->done->getKey())
        ->and($mail->message_uid)->toBe('moved-uid')
        ->and(PurchaseInvoice::query()
            ->whereRelation('communications', 'communications.id', $mail->getKey())
            ->count())->toBe(1);
});

test('leaves the mail in its folder without a target folder', function (): void {
    $this->inbox->update(['purchase_invoice_mail_folder_id' => null]);

    $mail = importMail($this->inbox, ['invoice.pdf' => invoicePdf()]);

    expect($this->remote->moves)->toBeEmpty()
        ->and($mail->mail_folder_id)->toBe($this->inbox->getKey())
        ->and(PurchaseInvoice::query()->count())->toBe(1);
});

test('leaves the mail in its folder when no purchase invoice was created', function (): void {
    $mail = importMail($this->inbox, ['notes.txt' => 'no invoice']);

    expect($this->remote->moves)->toBeEmpty()
        ->and($mail->mail_folder_id)->toBe($this->inbox->getKey())
        ->and(PurchaseInvoice::query()->exists())->toBeFalse();
});

test('leaves the mail in its folder when one of its invoices could not be created', function (): void {
    $known = invoicePdf();
    importMail(
        MailFolder::factory()->for($this->mailAccount)->create(['can_create_purchase_invoice' => true]),
        ['known.pdf' => $known]
    );

    $mail = importMail($this->inbox, ['new.pdf' => invoicePdf(), 'known.pdf' => $known]);

    expect($this->remote->moves)->toBeEmpty()
        ->and($mail->mail_folder_id)->toBe($this->inbox->getKey())
        ->and(PurchaseInvoice::query()->count())->toBe(2);
});

test('moves the mail although it carries a file that is no invoice', function (): void {
    $mail = importMail($this->inbox, ['invoice.pdf' => invoicePdf(), 'signature.txt' => 'no invoice']);

    expect($this->remote->moves)->toHaveCount(1)
        ->and($mail->mail_folder_id)->toBe($this->done->getKey());
});

test('keeps the purchase invoice and the mail when the move fails', function (): void {
    Exceptions::fake();
    $this->remote->failure = new RuntimeException('mail server refused');
    $this->inbox->update(['can_create_ticket' => true]);

    $mail = importMail($this->inbox, ['invoice.pdf' => invoicePdf()]);

    expect($this->remote->moves)->toHaveCount(1)
        ->and($mail->mail_folder_id)->toBe($this->inbox->getKey())
        ->and($mail->message_uid)->toBe('inbox-uid')
        ->and(PurchaseInvoice::query()
            ->whereRelation('communications', 'communications.id', $mail->getKey())
            ->count())->toBe(1);
    Exceptions::assertReported(
        fn (RuntimeException $exception): bool => $exception->getMessage() === 'mail server refused'
    );
});

test('queues the move of a mail picked by hand only after the purchase invoice is committed', function (): void {
    $this->inbox->update(['can_create_purchase_invoice' => false]);
    $mail = importMail($this->inbox, ['invoice.pdf' => invoicePdf()]);

    Queue::fake();
    CreatePurchaseInvoiceFromMail::make(['id' => $mail->getKey()])
        ->validate()
        ->execute();

    Queue::assertPushed(
        MoveMailMessage::class,
        fn (MoveMailMessage $job): bool => $job->afterCommit === true
            && $job->getData() === ['id' => $mail->getKey(), 'mail_folder_id' => $this->done->getKey()]
    );
});
