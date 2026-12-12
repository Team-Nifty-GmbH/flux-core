<?php

use FluxErp\Actions\MailMessage\CreateMailMessage;
use FluxErp\Listeners\MailMessage\CreateMailExecutedSubscriber;
use FluxErp\Models\Address;
use FluxErp\Models\Comment;
use FluxErp\Models\Contact;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\Tenant;
use FluxErp\Models\Ticket;
use FluxErp\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $contact = Contact::factory()->create();

    $this->address = Address::factory()->create([
        'contact_id' => $contact->id,
        'is_active' => true,
    ]);

    $this->mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->state(['can_create_ticket' => true]))
        ->create();
});

test('add comment to ticket from mail message', function (): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);
    $ticket = Ticket::factory()->create([
        'authenticatable_type' => $this->address->getMorphClass(),
        'authenticatable_id' => $this->address->getKey(),
    ]);
    $this->address->subscribeNotificationChannel($ticket->broadcastChannel());

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'text_body' => $textBody = faker()->text(),
        'html_body' => '<p>'
            . faker()->text()
            . '[flux:comment:' . $ticket->getMorphClass() . ':' . $ticket->getKey() . ']</p>',
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $result = $action->validate()->execute();

    expect($result)->not->toBeNull();
    expect($result->id)->not->toBeNull();
    Event::assertDispatched('action.executed: ' . CreateMailMessage::class);

    $listener = new CreateMailExecutedSubscriber();
    $listener->handle($action);

    $this->assertDatabaseHas('comments', [
        'comment' => $textBody,
        'is_internal' => false,
        'created_by' => $this->address->getMorphClass() . ':' . $this->address->getKey(),
    ]);

    expect($ticket->communications()->where('communications.id', $result->id)->exists())->toBeTrue();
});

test('strips quoted conversation from comment created from mail reply', function (): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);
    $ticket = Ticket::factory()->create([
        'authenticatable_type' => $this->address->getMorphClass(),
        'authenticatable_id' => $this->address->getKey(),
    ]);
    $this->address->subscribeNotificationChannel($ticket->broadcastChannel());

    $reply = 'habs freigegeben.' . PHP_EOL . 'Nächstes mal schreib ich den Mandanten dazu.';
    $token = '[flux:comment:' . $ticket->getMorphClass() . ':' . $ticket->getKey() . ']';
    $quotedHistory = 'Mit freundlichen Grüßen' . PHP_EOL . 'Alexander' . PHP_EOL
        . '[flux:quote]' . PHP_EOL
        . 'Hallo, es gibt eine neue Antwort auf Ihr Ticket.' . PHP_EOL
        . 'Vorherige Kommentare: Hier der Videolink' . PHP_EOL
        . 'Ursprüngliches Ticket: ...' . PHP_EOL
        . $token;

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'text_body' => $reply . PHP_EOL . $quotedHistory,
        'html_body' => '<p>' . $reply . '</p>'
            . '<span style="display: none">[flux:quote]</span>'
            . '<p>Vorherige Kommentare: Hier der Videolink' . $token . '</p>',
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $action->validate()->execute();

    $listener = new CreateMailExecutedSubscriber();
    $listener->handle($action);

    $comment = Comment::query()
        ->where('model_type', $ticket->getMorphClass())
        ->where('model_id', $ticket->getKey())
        ->latest('id')
        ->first();

    expect($comment)->not->toBeNull()
        ->and($comment->comment)->toContain('habs freigegeben')
        ->and($comment->comment)->not->toContain('Vorherige Kommentare')
        ->and($comment->comment)->not->toContain('Ursprüngliches Ticket')
        ->and($comment->comment)->not->toContain('flux:comment')
        ->and($comment->comment)->not->toContain('[flux:quote]');
});

test('purchase invoice from mail message skips supplier on tenant domain', function (
    array $tenantAttributes,
    string $senderDomain,
    bool $expectsContact
): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);

    $tenant = Tenant::factory()->create($tenantAttributes);

    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'rechnung@' . $senderDomain,
    ]);

    $mailFolder = MailFolder::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'can_create_purchase_invoice' => true,
    ]);

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $mailFolder->getKey(),
        'from' => 'Tester McTestFace <' . $address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'text_body' => faker()->text(),
        'html_body' => '<p>' . faker()->text() . '</p>',
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $message = $action->validate()->execute();

    $message->addMediaFromString(
        "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
        . "3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 10 10]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
    )
        ->usingFileName('invoice.pdf')
        ->toMediaCollection('attachments');
    $message->refresh();

    (new CreateMailExecutedSubscriber())->handle($action);

    $purchaseInvoice = PurchaseInvoice::query()->latest('id')->first();

    expect($purchaseInvoice)->not->toBeNull()
        ->and($purchaseInvoice->contact_id)->toBe($expectsContact ? $contact->getKey() : null);

    if (! $expectsContact) {
        // The matching tenant owns the invoice, not the default tenant.
        expect($purchaseInvoice->tenant_id)->toBe($tenant->getKey())
            ->and($tenant->refresh()->is_default)->toBeFalse();
    }
})->with([
    'tenant email domain' => [['email' => 'buchhaltung@team-nifty.test'], 'team-nifty.test', false],
    'tenant website domain' => [['website' => 'https://www.team-nifty.test/impressum'], 'team-nifty.test', false],
    'tenant email subdomain' => [['email' => 'buchhaltung@team-nifty.test'], 'mail.team-nifty.test', false],
    'foreign domain' => [['email' => 'buchhaltung@team-nifty.test'], 'supplier.test', true],
    'domain suffix lookalike' => [['email' => 'buchhaltung@team-nifty.test'], 'notteam-nifty.test', true],
    'tenant website without a dot' => [['website' => 'test'], 'supplier.test', true],
]);

test('purchase invoice from mail message only for invoice files', function (): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);

    $mailFolder = MailFolder::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'can_create_purchase_invoice' => true,
    ]);

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $mailFolder->getKey(),
        'from' => 'Supplier <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'text_body' => faker()->text(),
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $message = $action->validate()->execute();

    $png = fn (int $kiloBytes): string => UploadedFile::fake()->image('image.png', 120, 40)->getContent()
        . random_bytes($kiloBytes * 1024);

    $attachments = [
        ['invoice.pdf', "%PDF-1.4\n" . random_bytes(2048), []],
        ['xrechnung.xml', '<?xml version="1.0"?><Invoice>' . Str::uuid() . '</Invoice>', []],
        ['image1.jpeg', UploadedFile::fake()->image('image1.jpeg', 200, 80)->getContent() . random_bytes(1024), []],
        ['logo.png', $png(8), []],
        ['ATT00001.png', $png(2), []],
        ['banner.png', $png(200), ['is_inline' => true]],
        ['receipt.png', $png(200), []],
    ];

    foreach ($attachments as [$fileName, $content, $customProperties]) {
        $message->addMediaFromString($content)
            ->usingFileName($fileName)
            ->withCustomProperties($customProperties)
            ->toMediaCollection('attachments');
    }
    $message->refresh();

    (new CreateMailExecutedSubscriber())->handle($action);

    $fileNames = PurchaseInvoice::query()
        ->whereHas('communications', fn (Builder $query) => $query->whereKey($message->getKey()))
        ->with('media')
        ->get()
        ->map(fn (PurchaseInvoice $purchaseInvoice) => $purchaseInvoice->getFirstMedia('purchase_invoice')?->file_name)
        ->sort()
        ->values()
        ->all();

    expect($fileNames)->toBe(['invoice.pdf', 'receipt.png']);
});

test('purchase invoice from mail message skips an e-invoice xml next to its pdf', function (
    array $attachments,
    array $expected
): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);

    $mailFolder = MailFolder::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'can_create_purchase_invoice' => true,
    ]);

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $mailFolder->getKey(),
        'from' => 'Supplier <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'text_body' => faker()->text(),
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $message = $action->validate()->execute();

    $knownPdf = "%PDF-1.4\n" . Str::uuid();
    PurchaseInvoice::factory()->create(['hash' => md5($knownPdf)]);

    foreach ($attachments as $fileName) {
        $message->addMediaFromString(
            match (true) {
                $fileName === 'AGB.pdf' => $knownPdf,
                str_ends_with($fileName, '.pdf') => "%PDF-1.4\n" . random_bytes(2048),
                default => '<?xml version="1.0"?><Invoice>' . Str::uuid() . '</Invoice>',
            }
        )
            ->usingFileName($fileName)
            ->toMediaCollection('attachments');
    }
    $message->refresh();

    (new CreateMailExecutedSubscriber())->handle($action);

    $fileNames = PurchaseInvoice::query()
        ->whereHas('communications', fn (Builder $query) => $query->whereKey($message->getKey()))
        ->with('media')
        ->get()
        ->map(fn (PurchaseInvoice $purchaseInvoice) => $purchaseInvoice->getFirstMedia('purchase_invoice')?->file_name)
        ->sort()
        ->values()
        ->all();

    expect($fileNames)->toBe($expected);
})->with([
    'pdf with xml' => [['RE-1001.pdf', 'xrechnung.xml'], ['RE-1001.pdf']],
    'xml only' => [['xrechnung.xml'], ['xrechnung.xml']],
    'two pdfs with matching xml' => [
        ['RE-1001.pdf', 'RE-1001.xml', 'RE-1002.pdf', 're-1002.XML'],
        ['RE-1001.pdf', 'RE-1002.pdf'],
    ],
    'two pdfs with unmatched xml' => [
        ['RE-1001.pdf', 'RE-1002.pdf', 'xrechnung.xml'],
        ['RE-1001.pdf', 'RE-1002.pdf', 'xrechnung.xml'],
    ],
    'xml next to an already imported pdf' => [['AGB.pdf', 'xrechnung.xml'], ['xrechnung.xml']],
]);

test('create ticket from mail message', function (): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => $subject = Str::uuid()->toString(),
        'text_body' => faker()->text(),
        'html_body' => '<p>' . faker()->text() . '</p>',
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $result = $action->validate()->execute();

    expect($result)->not->toBeNull();
    expect($result->id)->not->toBeNull();
    Event::assertDispatched('action.executed: ' . CreateMailMessage::class);

    $listener = new CreateMailExecutedSubscriber();
    $listener->handle($action);

    $this->assertDatabaseHas('tickets', [
        'title' => $subject,
        'description' => $action->getData('text_body'),
        'created_by' => $this->address->getMorphClass() . ':' . $this->address->getKey(),
    ]);
});

test('create ticket from mail message without text body', function (?string $textBody, ?string $htmlBody, string $expected): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);
    file_put_contents($path = tempnam(sys_get_temp_dir(), 'imap_'), 'log');

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => $subject = Str::uuid()->toString(),
        'text_body' => $textBody,
        'html_body' => $htmlBody,
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
        'attachments' => [
            ['file_name' => 'protocol.txt', 'name' => 'protocol.txt', 'media' => $path],
        ],
    ]);
    $action->validate()->execute();

    (new CreateMailExecutedSubscriber())->handle($action);

    $ticket = Ticket::query()->where('title', $subject)->first();

    expect($ticket)->not->toBeNull()
        ->and($ticket->media()->count())->toBeGreaterThan(0)
        ->and($ticket->description)->toBe($expected === '{subject}' ? $subject : $expected);
})->with([
    'empty text body, html body' => ['', '<p>Das Protokoll von nuxfon hängt an.</p>', '<p>Das Protokoll von nuxfon hängt an.</p>'],
    'empty text and html body' => ['', '', '{subject}'],
    'null bodies' => [null, null, '{subject}'],
    'too short body' => ['Hi', null, '{subject}'],
]);

test('comment from mail keeps only safe html', function (?string $textBody, ?string $htmlBody, string $expected): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);
    $ticket = Ticket::factory()->create([
        'authenticatable_type' => $this->address->getMorphClass(),
        'authenticatable_id' => $this->address->getKey(),
    ]);
    $this->address->subscribeNotificationChannel($ticket->broadcastChannel());

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => $subject = '[flux:comment:' . $ticket->getMorphClass() . ':' . $ticket->getKey() . ']',
        'text_body' => $textBody,
        'html_body' => $htmlBody,
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $action->validate()->execute();

    (new CreateMailExecutedSubscriber())->handle($action);

    $comment = Comment::query()
        ->where('model_type', $ticket->getMorphClass())
        ->where('model_id', $ticket->getKey())
        ->first();

    expect($comment?->comment)->toBe(str_replace('{subject}', $subject, $expected));
})->with([
    'html body without any safe content' => [
        '',
        "<html>\n<head>\n<style>p { color: red; }</style>\n</head>\n<body>\n<script>alert(1)</script>\n</body>\n</html>",
        '{subject}',
    ],
    'html body only' => [
        '',
        '<p>Danke</p><img src="x" onerror="alert(1)"><script>alert(2)</script><a href="javascript:alert(3)">Link</a>',
        '<p>Danke</p><img src="x" /><a>Link</a>',
    ],
    'text body with markup characters' => [
        "Danke &amp; Grüße\n5 > 3 &lt;b&gt;",
        null,
        "Danke &amp; Grüße<br />\n5 &gt; 3 &lt;b&gt;",
    ],
    'long html body' => [
        '',
        '<p>' . str_repeat('a', 30000) . '</p><p>Ende</p>',
        '<p>' . str_repeat('a', 30000) . '</p><p>Ende</p>',
    ],
]);

test('comment from mail only by a recipient of the comment mails', function (string $sender, string $expected): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);
    $ticket = Ticket::factory()->create([
        'authenticatable_type' => $this->address->getMorphClass(),
        'authenticatable_id' => $this->address->getKey(),
    ]);
    $this->address->subscribeNotificationChannel($ticket->broadcastChannel());

    $user = User::factory()->create(['is_active' => true]);
    $user->subscribeNotificationChannel(
        $ticket->broadcastChannel(),
        'eloquent.created: ' . resolve_static(Comment::class, 'class')
    );

    $otherAddress = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'is_active' => true,
    ]);
    $otherAddress->subscribeNotificationChannel(
        Ticket::factory()
            ->create([
                'authenticatable_type' => $otherAddress->getMorphClass(),
                'authenticatable_id' => $otherAddress->getKey(),
            ])
            ->broadcastChannel()
    );

    $inactiveAddress = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'is_active' => true,
    ]);
    $inactiveAddress->subscribeNotificationChannel($ticket->broadcastChannel());
    $inactiveAddress->update(['is_active' => false]);

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester <' . match ($sender) {
            'subscribed address' => $this->address->email_primary,
            'subscribed address login' => $this->address->email,
            'subscribed user' => $user->email,
            'other address' => $otherAddress->email_primary,
            'inactive address' => $inactiveAddress->email_primary,
            'unknown' => 'unknown@example.org',
        } . '>',
        'to' => [$this->mailAccount->email],
        'subject' => $subject = 'Re: [flux:comment:' . $ticket->getMorphClass() . ':' . $ticket->getKey() . ']',
        'text_body' => 'Danke',
        'html_body' => '<p>Danke</p>',
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $action->validate()->execute();

    (new CreateMailExecutedSubscriber())->handle($action);

    $comment = Comment::query()
        ->where('model_type', $ticket->getMorphClass())
        ->where('model_id', $ticket->getKey())
        ->first();
    $newTicket = Ticket::query()->where('title', $subject)->first();

    expect($comment?->getRawOriginal('created_by'))->toBe(match ($expected) {
        'address comment' => $this->address->getMorphClass() . ':' . $this->address->getKey(),
        'internal user comment' => $user->getMorphClass() . ':' . $user->getKey(),
        default => null,
    })
        ->and($comment?->is_internal)->toBe(match ($expected) {
            'address comment' => false,
            'internal user comment' => true,
            default => null,
        })
        ->and($newTicket?->getRawOriginal('created_by'))->toBe(match ($sender) {
            'other address' => $otherAddress->getMorphClass() . ':' . $otherAddress->getKey(),
            'inactive address' => $inactiveAddress->getMorphClass() . ':' . $inactiveAddress->getKey(),
            default => null,
        });
})->with([
    'subscribed address' => ['subscribed address', 'address comment'],
    'subscribed address by login email' => ['subscribed address login', 'address comment'],
    'subscribed user' => ['subscribed user', 'internal user comment'],
    'address subscribed to another ticket' => ['other address', 'ticket'],
    'inactive subscribed address' => ['inactive address', 'ticket'],
    'unknown sender' => ['unknown', 'nothing'],
]);

test('ticket from mail keeps only safe html', function (): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => $subject = Str::uuid()->toString(),
        'text_body' => '',
        'html_body' => '<p>Danke für die Hilfe</p><img src="x" onerror="alert(1)"><script>alert(2)</script>',
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $action->validate()->execute();

    (new CreateMailExecutedSubscriber())->handle($action);

    $ticket = Ticket::query()->where('title', $subject)->first();

    expect($ticket)->not->toBeNull()
        ->and($ticket->description)->toBe('<p>Danke für die Hilfe</p><img src="x" />');
});

test('keeps special characters in the subject', function (string $subject, string $expected): void {
    $result = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => $subject,
        'text_body' => faker()->text(),
        'html_body' => '<p>' . faker()->text() . '</p>',
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ])
        ->validate()
        ->execute();

    expect($expected)->toBe($result->subject);
})->with([
    'umlauts' => ['Kündigung des Tee Abo Vertrags', 'Kündigung des Tee Abo Vertrags'],
    'dash and umlaut' => ['Gmund Colors – mehr Möglichkeiten', 'Gmund Colors – mehr Möglichkeiten'],
    'emoji' => ['📦 Dein Paket wurde geliefert', '📦 Dein Paket wurde geliefert'],
    'encoded word' => ['=?UTF-8?Q?Login_nicht_m=C3=B6glich?=', 'Login nicht möglich'],
    'partly encoded' => ['Neu =?utf-8?b?ZsO8cg==?= Sie', 'Neu für Sie'],
    'iso encoded word' => ['=?iso-8859-1?Q?Restbest=E4nde_2026?=', 'Restbestände 2026'],
    'question marks' => ['Preis: 5? oder 6?', 'Preis: 5? oder 6?'],
]);

test('keeps special characters in the html body', function (): void {
    $result = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'text_body' => faker()->text(),
        'html_body' => '<p>Grüße aus München – 100 % Bio 🍵</p>',
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ])
        ->validate()
        ->execute();

    expect('<p>Grüße aus München – 100 % Bio 🍵</p>')->toBe($result->html_body);
});

test('skips a blocked attachment and keeps the others', function (): void {
    $blocked = tempnam(sys_get_temp_dir(), 'logo_');
    file_put_contents($blocked, 'logo content');
    $allowed = tempnam(sys_get_temp_dir(), 'invoice_');
    file_put_contents($allowed, 'invoice content');
    FluxErp\Models\BlockedFile::query()->create(['hash' => md5_file($blocked), 'file_name' => 'logo.txt']);

    $message = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'attachments' => [
            ['file_name' => 'logo.txt', 'name' => 'logo.txt', 'media' => $blocked],
            ['file_name' => 'invoice.txt', 'name' => 'invoice.txt', 'media' => $allowed],
        ],
    ])->validate()->execute();

    expect($message->getMedia('attachments')->pluck('file_name')->all())->toBe(['invoice.txt']);
});

test('skips an attachment with a disallowed extension and keeps the others', function (): void {
    Log::spy();
    $files = collect(['December_Itinerary.shtml', 'imglib.php', 'invoice.txt'])
        ->mapWithKeys(function (string $name): array {
            $path = tempnam(sys_get_temp_dir(), 'imap_');
            file_put_contents($path, $name . ' content');

            return [$name => $path];
        });

    $message = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'attachments' => $files
            ->map(fn (string $path, string $name): array => ['file_name' => $name, 'name' => $name, 'media' => $path])
            ->values()
            ->all(),
    ])->validate()->execute();

    expect($message->getMedia('attachments')->pluck('file_name')->all())->toBe(['invoice.txt']);
    Log::shouldHaveReceived('warning')->twice();
});

test('skips a blocked attachment given as content', function (): void {
    FluxErp\Models\BlockedFile::query()->create(['hash' => md5('logo content'), 'file_name' => 'logo.txt']);

    $message = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'from' => 'Tester McTestFace <' . $this->address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'attachments' => [
            ['file_name' => 'logo.txt', 'name' => 'logo.txt', 'media' => 'logo content'],
        ],
    ])->validate()->execute();

    expect($message->getMedia('attachments'))->toHaveCount(0);
});

test('stores a long subject, sender and message id in full', function (string $subject, string $expected): void {
    $from = str_repeat('N', 400) . ' <sender@example.com>';
    $messageId = '<' . str_repeat('a', 900) . '@example.com>';

    $result = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'message_id' => $messageId,
        'from' => $from,
        'subject' => $subject,
        'communication_type_enum' => 'mail',
        'tags' => [],
    ])
        ->validate()
        ->execute()
        ->fresh();

    expect($result->subject)->toBe($expected)
        ->and($result->from)->toBe($from)
        ->and($result->message_id)->toBe($messageId);
})->with([
    'plain' => [str_repeat('s', 400), str_repeat('s', 400)],
    'mime encoded' => ['=?UTF-8?B?' . base64_encode(str_repeat('ä', 400)) . '?=', str_repeat('ä', 400)],
]);

test('rejects a message id longer than 998 characters', function (): void {
    expect(fn () => CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->id,
        'mail_folder_id' => $this->mailAccount->mailFolders->first()->id,
        'message_id' => '<' . str_repeat('a', 998) . '>',
        'from' => 'sender@example.com',
        'subject' => 'Too long',
        'communication_type_enum' => 'mail',
        'tags' => [],
    ])->validate())->toThrow(ValidationException::class);
});

test('purchase invoice from mail message lands on the tenant of the mail account', function (
    string $mailAccountState,
    bool $fromOwnDomain,
    string $expectedTenant
): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);

    $mailAccountTenant = Tenant::factory()->create(['email' => 'buchhaltung@mailbox-tenant.test']);
    $contactTenant = Tenant::factory()->create(['email' => 'office@contact-tenant.test']);
    $domainTenant = Tenant::factory()->create(['email' => 'office@own-domain.test']);

    $contact = Contact::factory()->create();
    $contact->tenants()->sync([$contactTenant->getKey()]);
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => $fromOwnDomain ? 'office@own-domain.test' : 'rechnung@supplier.test',
    ]);

    $this->mailAccount->update([
        'tenant_id' => in_array($mailAccountState, ['tenant', 'trashed tenant'])
            ? $mailAccountTenant->getKey()
            : null,
    ]);

    if ($mailAccountState === 'trashed tenant') {
        $mailAccountTenant->delete();
    }

    $mailFolder = MailFolder::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'can_create_purchase_invoice' => true,
    ]);

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $mailFolder->getKey(),
        'from' => 'Sender <' . $address->email_primary . '>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'text_body' => faker()->text(),
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $message = $action->validate()->execute();

    if ($mailAccountState === 'no mail account') {
        $message->update(['mail_account_id' => null]);
    }

    $message->addMediaFromString(
        "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
        . "3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 10 10]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
    )
        ->usingFileName('invoice.pdf')
        ->toMediaCollection('attachments');
    $message->refresh();

    (new CreateMailExecutedSubscriber())->handle($action);

    $expected = [
        'mail account' => $mailAccountTenant,
        'contact' => $contactTenant,
        'domain' => $domainTenant,
    ][$expectedTenant];

    expect(PurchaseInvoice::query()->latest('id')->first()?->tenant_id)->toBe($expected->getKey());
})->with([
    'mail account tenant wins over the supplier contact' => ['tenant', false, 'mail account'],
    'without mail account tenant the supplier contact decides' => ['no tenant', false, 'contact'],
    'without mail account the supplier contact decides' => ['no mail account', false, 'contact'],
    'soft deleted mail account tenant falls through to the supplier contact' => ['trashed tenant', false, 'contact'],
    'own domain wins over the mail account tenant' => ['tenant', true, 'domain'],
]);

test('purchase invoice from mail message survives a missing default tenant', function (): void {
    Event::fake('action.executed: ' . CreateMailMessage::class);
    Tenant::query()->update(['is_default' => false]);
    Cache::memo()->forget('default_' . morph_alias(Tenant::class));

    $mailFolder = MailFolder::factory()->create([
        'mail_account_id' => $this->mailAccount->getKey(),
        'can_create_purchase_invoice' => true,
    ]);

    $action = CreateMailMessage::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'mail_folder_id' => $mailFolder->getKey(),
        'from' => 'Sender <rechnung@unknown-supplier.test>',
        'to' => [$this->mailAccount->email],
        'subject' => Str::uuid()->toString(),
        'text_body' => faker()->text(),
        'communication_type_enum' => 'mail',
        'date' => now()->format('Y-m-d H:i:s'),
        'tags' => [],
    ]);
    $message = $action->validate()->execute();
    $message->addMediaFromString(
        "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
        . "3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 10 10]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
    )
        ->usingFileName('invoice.pdf')
        ->toMediaCollection('attachments');
    $message->refresh();

    (new CreateMailExecutedSubscriber())->handle($action);

    expect(PurchaseInvoice::query()->count())->toBe(1);
});
