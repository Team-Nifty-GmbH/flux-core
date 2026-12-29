<?php

use FluxErp\Actions\MailMessage\CreatePurchaseInvoiceFromMail;
use FluxErp\Models\Address;
use FluxErp\Models\Communication;
use FluxErp\Models\Contact;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PurchaseInvoice;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'email_primary' => 'rechnung@supplier.test',
    ]);
    $mailAccount = MailAccount::factory()->create();

    // A folder that does not create purchase invoices on its own, the mail is picked by hand.
    $mailFolder = MailFolder::factory()->for($mailAccount)->create(['can_create_purchase_invoice' => false]);

    $this->mail = Communication::factory()->create([
        'mail_account_id' => $mailAccount->getKey(),
        'mail_folder_id' => $mailFolder->getKey(),
        'communication_type_enum' => 'mail',
        'from' => 'Supplier <' . $address->email_primary . '>',
        'date' => '2026-12-01 09:30:00',
    ]);
});

function attachInvoiceToMail(Communication $mail): void
{
    $mail->addMediaFromString(
        "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
        . "3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 10 10]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
    )
        ->usingFileName('invoice.pdf')
        ->toMediaCollection('attachments');
}

test('creates a purchase invoice from each invoice file of a mail', function (): void {
    attachInvoiceToMail($this->mail);

    $purchaseInvoices = CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute();

    expect($purchaseInvoices)->toHaveCount(1)
        ->and($purchaseInvoices->first())
        ->contact_id->toBe($this->contact->getKey())
        ->invoice_date->toDateString()->toBe('2026-12-01')
        ->and($purchaseInvoices->first()->getFirstMedia('purchase_invoice')?->file_name)->toBe('invoice.pdf')
        ->and($purchaseInvoices->first()->communications()->pluck('communications.id')->all())
        ->toBe([$this->mail->getKey()]);
});

test('takes the payment type of the sender only when it is valid for purchases', function (bool $isPurchase): void {
    $paymentType = PaymentType::factory()->create([
        'is_active' => true,
        'is_purchase' => $isPurchase,
        'is_sales' => true,
    ]);
    $this->contact->update(['payment_type_id' => $paymentType->getKey(), 'purchase_payment_type_id' => null]);
    attachInvoiceToMail($this->mail);

    $purchaseInvoices = CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute();

    expect($purchaseInvoices)->toHaveCount(1)
        ->and($purchaseInvoices->first()->payment_type_id)->toBe($isPurchase ? $paymentType->getKey() : null);
})->with(['purchase' => true, 'sales only' => false]);

test('falls back to the payment type of the sender when the purchase one is inactive', function (): void {
    $inactive = PaymentType::factory()->create(['is_active' => false, 'is_purchase' => true]);
    $valid = PaymentType::factory()->create(['is_active' => true, 'is_purchase' => true]);
    $this->contact->update([
        'payment_type_id' => $valid->getKey(),
        'purchase_payment_type_id' => $inactive->getKey(),
    ]);
    attachInvoiceToMail($this->mail);

    $purchaseInvoices = CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute();

    expect($purchaseInvoices->first()->payment_type_id)->toBe($valid->getKey());
});

test('refuses a mail that already has a purchase invoice', function (): void {
    attachInvoiceToMail($this->mail);
    CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])->validate()->execute();

    expect(fn () => CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'already has a purchase invoice');

    expect(PurchaseInvoice::query()->count())->toBe(1);
});

test('refuses a mail without attachments', function (): void {
    expect(fn () => CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'has no attachment');

    expect(PurchaseInvoice::query()->exists())->toBeFalse();
});

test('refuses a mail whose attachments are no invoice', function (): void {
    $this->mail->addMediaFromString(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='))
        ->usingFileName('logo.png')
        ->toMediaCollection('attachments');

    expect(fn () => CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'could be stored as a purchase invoice');

    expect(PurchaseInvoice::query()->exists())->toBeFalse();
});

test('leaves no purchase invoice behind when its file cannot be stored', function (): void {
    // An empty file is refused by the purchase invoice collection after the invoice row was written.
    $this->mail->addMediaFromString('')
        ->usingFileName('invoice.pdf')
        ->toMediaCollection('attachments');

    expect(fn () => CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'could be stored as a purchase invoice');

    expect(PurchaseInvoice::withTrashed()->exists())->toBeFalse();
});

test('names the reason when an attachment was already stored as a purchase invoice', function (): void {
    attachInvoiceToMail($this->mail);
    CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])->validate()->execute();

    $secondMail = $this->mail->replicate(['uuid', 'message_id', 'message_uid']);
    $secondMail->save();
    attachInvoiceToMail($secondMail);

    $errors = [];

    try {
        CreatePurchaseInvoiceFromMail::make(['id' => $secondMail->getKey()])
            ->validate()
            ->execute();
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    // The first message stays a translation key of its own, the reasons follow separately.
    expect($errors)->toBe([
        'id' => [
            'No attachment of the mail could be stored as a purchase invoice.',
            'invoice.pdf: ' . __('This file has already been uploaded as a purchase invoice.'),
        ],
    ]);

    expect(PurchaseInvoice::query()->count())->toBe(1);
});

test('names the reason in the language of the user', function (): void {
    app()->setLocale('de');
    attachInvoiceToMail($this->mail);
    file_put_contents($this->mail->getFirstMedia('attachments')->getPath(), 'plain text');

    $errors = [];

    try {
        CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
            ->validate()
            ->execute();
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect(data_get($errors, 'id.1'))->toBe('invoice.pdf: Die Datei ist ungültig');
});

test('leaves the activity causer as it was after looking up the sender', function (): void {
    attachInvoiceToMail($this->mail);
    $agent = FluxErp\Models\User::factory()->create();
    $resolver = app(Spatie\Activitylog\Support\CauserResolver::class);
    $resolver->setCauser($agent);

    CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])->validate()->execute();

    expect($resolver->resolve()?->is($agent))->toBeTrue();
});

test('creates purchase invoices only from the chosen attachments', function (): void {
    foreach (['invoice', 'delivery-note', 'payslip'] as $name) {
        $media[$name] = $this->mail->addMediaFromString("%PDF-1.4\n% " . $name . "\n%%EOF\n")
            ->usingFileName($name . '.pdf')
            ->toMediaCollection('attachments');
    }

    $purchaseInvoices = CreatePurchaseInvoiceFromMail::make([
        'id' => $this->mail->getKey(),
        'media_ids' => [$media['invoice']->getKey()],
    ])
        ->validate()
        ->execute();

    expect($purchaseInvoices)->toHaveCount(1)
        ->and(PurchaseInvoice::query()->sole()->getFirstMedia('purchase_invoice')?->file_name)->toBe('invoice.pdf')
        ->and($this->mail->refresh()->getMedia('attachments'))->toHaveCount(3);
});

test('takes a chosen image that is too small to be picked on its own', function (): void {
    $receipt = $this->mail->addMediaFromString(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='))
        ->usingFileName('receipt.png')
        ->toMediaCollection('attachments');

    CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey(), 'media_ids' => [$receipt->getKey()]])
        ->validate()
        ->execute();

    expect(PurchaseInvoice::query()->sole()->getFirstMedia('purchase_invoice')?->file_name)->toBe('receipt.png');
});

test('refuses a chosen file that is not attached to the mail', function (): void {
    attachInvoiceToMail($this->mail);
    $otherMail = Communication::factory()->create(['communication_type_enum' => 'mail']);
    attachInvoiceToMail($otherMail);
    $foreignId = $otherMail->getFirstMedia('attachments')->getKey();

    expect(fn () => CreatePurchaseInvoiceFromMail::make([
        'id' => $this->mail->getKey(),
        'media_ids' => [$this->mail->getFirstMedia('attachments')->getKey(), $foreignId],
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'Not an attachment of the mail: ' . $foreignId);

    expect(PurchaseInvoice::query()->exists())->toBeFalse();
});

test('refuses an empty choice instead of taking every attachment', function (mixed $mediaIds): void {
    attachInvoiceToMail($this->mail);

    expect(fn () => CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey(), 'media_ids' => $mediaIds])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class);

    expect(PurchaseInvoice::query()->exists())->toBeFalse();
})->with(['empty list' => [[]], 'null' => [null]]);

test('takes a chosen xml next to a chosen pdf of another invoice', function (): void {
    attachInvoiceToMail($this->mail);
    $this->mail->addMediaFromString('<?xml version="1.0" encoding="UTF-8"?><Invoice><ID>B</ID></Invoice>')
        ->usingFileName('other-invoice.xml')
        ->toMediaCollection('attachments');

    CreatePurchaseInvoiceFromMail::make([
        'id' => $this->mail->getKey(),
        'media_ids' => $this->mail->getMedia('attachments')->modelKeys(),
    ])
        ->validate()
        ->execute();

    expect(PurchaseInvoice::query()->get()
        ->map(fn (PurchaseInvoice $invoice) => $invoice->getFirstMedia('purchase_invoice')?->file_name)
        ->sort()->values()->all()
    )->toBe(['invoice.pdf', 'other-invoice.xml']);
});

test('names the attachment it left out while another one became a purchase invoice', function (): void {
    foreach (['first', 'copy'] as $name) {
        $this->mail->addMediaFromString("%PDF-1.4\n% same file\n%%EOF\n")
            ->usingFileName($name . '.pdf')
            ->toMediaCollection('attachments');
    }

    $action = CreatePurchaseInvoiceFromMail::make([
        'id' => $this->mail->getKey(),
        'media_ids' => $this->mail->getMedia('attachments')->modelKeys(),
    ])->validate();

    expect($action->execute())->toHaveCount(1)
        ->and($action->getAttachmentErrors())->toHaveCount(1)
        ->and($action->getAttachmentErrors()[0])->toStartWith('copy.pdf: ');
});
