<?php

use FluxErp\Actions\MailMessage\CreatePurchaseInvoiceFromMail;
use FluxErp\Models\Address;
use FluxErp\Models\Communication;
use FluxErp\Models\Contact;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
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

test('refuses a mail that already has a purchase invoice', function (): void {
    attachInvoiceToMail($this->mail);
    CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])->validate()->execute();

    expect(fn () => CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'already has a purchase invoice');

    expect(PurchaseInvoice::query()->count())->toBe(1);
});

test('turns the body of a mail without attachments into the purchase invoice file', function (): void {
    // Payment receipts (e.g. sent through Stripe) carry the invoice in the mail text only.
    $this->mail->update(['html_body' => '<p>Payment receipt 1726-3083</p><p>Amount paid 176,25 €</p>']);

    $purchaseInvoices = CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute();

    $file = $purchaseInvoices->first()?->getFirstMedia('purchase_invoice');

    expect($purchaseInvoices)->toHaveCount(1)
        ->and($purchaseInvoices->first())
        ->contact_id->toBe($this->contact->getKey())
        ->invoice_date->toDateString()->toBe('2026-12-01')
        ->and($file?->mime_type)->toBe('application/pdf')
        ->and(file_get_contents($file->getPath()))->toStartWith('%PDF')
        ->and($purchaseInvoices->first()->communications()->pluck('communications.id')->all())
        ->toBe([$this->mail->getKey()])
        ->and($this->mail->fresh()->getMedia('attachments'))->toBeEmpty();
});

test('turns the body into the file when the attachments are no invoice', function (): void {
    $this->mail->update(['text_body' => 'Payment receipt 1726-3083, amount paid 176,25 €']);
    $this->mail->addMediaFromString(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='))
        ->usingFileName('logo.png')
        ->toMediaCollection('attachments');

    $purchaseInvoices = CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute();

    expect($purchaseInvoices)->toHaveCount(1)
        ->and($purchaseInvoices->first()->getFirstMedia('purchase_invoice')?->mime_type)
        ->toBe('application/pdf');
});

test('refuses a mail without invoice file and without body', function (): void {
    $this->mail->update(['html_body' => null, 'text_body' => ' ']);

    expect(fn () => CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'neither an attachment nor a text');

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

test('leaves the activity causer as it was after looking up the sender', function (): void {
    attachInvoiceToMail($this->mail);
    $agent = FluxErp\Models\User::factory()->create();
    $resolver = app(Spatie\Activitylog\Support\CauserResolver::class);
    $resolver->setCauser($agent);

    CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])->validate()->execute();

    expect($resolver->resolve()?->is($agent))->toBeTrue();
});

test('turns the plain text of a mail without attachments into the file', function (): void {
    $this->mail->update(['html_body' => null, 'text_body' => 'Payment receipt 1726-3083, amount paid 176,25 €']);

    $purchaseInvoices = CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute();

    expect($purchaseInvoices)->toHaveCount(1)
        ->and($this->mail->fresh()->getMedia('communication-view'))->toBeEmpty();
});

test('turns the body into the file when the attachment is no file a purchase invoice takes', function (): void {
    $this->mail->update(['html_body' => '<p>Payment receipt 1726-3083</p>']);
    $this->mail->addMediaFromString("BEGIN:VCALENDAR\nEND:VCALENDAR\n")
        ->usingFileName('invite.ics')
        ->toMediaCollection('attachments');

    expect(CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])->validate()->execute())
        ->toHaveCount(1);
});

test('refuses a mail whose html holds no text', function (): void {
    $this->mail->update(['html_body' => '<html><body><div> </div></body></html>', 'text_body' => null]);

    expect(fn () => CreatePurchaseInvoiceFromMail::make(['id' => $this->mail->getKey()])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'neither an attachment nor a text');
});

test('prints the body of a mail only once into a purchase invoice', function (): void {
    $this->mail->update(['html_body' => '<p>Payment receipt 1726-3083</p>']);
    $subscriber = app(FluxErp\Listeners\MailMessage\CreateMailExecutedSubscriber::class)->findAddress($this->mail);

    expect($subscriber->createPurchaseInvoiceFromBody($this->mail))->toHaveCount(1)
        ->and($subscriber->createPurchaseInvoiceFromBody($this->mail))->toBeNull()
        ->and(PurchaseInvoice::query()->count())->toBe(1);
});
