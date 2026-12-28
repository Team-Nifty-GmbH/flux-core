<?php

use FluxErp\Actions\MailMessage\CreatePurchaseInvoiceFromMail;
use FluxErp\Actions\MailMessage\SendMail;
use FluxErp\Actions\Media\DownloadMedia;
use FluxErp\Actions\Media\DownloadMultipleMedia;
use FluxErp\Actions\Media\UpdateMedia;
use FluxErp\Actions\PrintJob\CreatePrintJob;
use FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\DataTables\MediaGrid;
use FluxErp\Livewire\DataTables\MediaList;
use FluxErp\Livewire\DataTables\TaskList;
use FluxErp\Livewire\Ticket\Communication as CommunicationTab;
use FluxErp\Models\Address;
use FluxErp\Models\Comment;
use FluxErp\Models\Communication;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Employee;
use FluxErp\Models\MailAccount;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Permission;
use FluxErp\Models\PriceList;
use FluxErp\Models\Printer;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\Role;
use FluxErp\Models\Task;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Support\MediaLibrary\MediaAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Exceptions\UnauthorizedException;

beforeEach(function (): void {
    foreach (['tasks.{id}.get', 'contacts.{id?}.get', 'media.get', 'settings.users.get'] as $name) {
        Permission::findOrCreate($name, 'web');
    }

    $this->createMedia = function (?Model $record, string $collection = 'default'): Media {
        $media = Media::factory()->create([
            'model_type' => $record?->getMorphClass() ?? morph_alias(Task::class),
            'model_id' => $record?->getKey() ?? 0,
            'collection_name' => $collection,
            'disk' => 'public',
            'conversions_disk' => 'public',
        ]);

        Storage::disk('public')->put($media->getPathRelativeToRoot(), 'file-content');

        return $media;
    };

    $this->task = Task::factory()->create();
    $this->media = ($this->createMedia)($this->task);
    $this->actingAs($this->user, 'web');
});

test('file routes follow the page of the record', function (string $path): void {
    $url = str_replace(
        ['{id}', '{file}'],
        [$this->media->getKey(), $this->media->file_name],
        $path
    );

    $this->get($url)->assertForbidden();

    $this->user->givePermissionTo('tasks.{id}.get');

    $this->get($url)->assertOk();
})->with([
    'show' => '/media/{id}',
    'private' => '/media-private/{id}/{file}',
    'media' => '/media/{id}/{file}',
]);

test('every kind of record decides on its files', function (Closure $record, string $permission): void {
    Permission::findOrCreate($permission, 'web');
    $record = $record();
    $media = ($this->createMedia)($record, 'attachments');

    // a role for daily work without the page of the record
    $this->user->assignRole(
        Role::findOrCreate('Service', 'web')->givePermissionTo('tasks.{id}.get')
    );

    $this->get('/media/' . $media->getKey())->assertForbidden();

    $this->user->givePermissionTo($permission);

    $this->get('/media/' . $media->getKey())->assertOk();
})->with([
    'order' => [
        function (): Order {
            $contact = Contact::factory()->create();

            return Order::factory()->create([
                'address_invoice_id' => Address::factory()->create(['contact_id' => $contact->getKey()])->getKey(),
                'contact_id' => $contact->getKey(),
                'currency_id' => Currency::factory()->create()->getKey(),
                'language_id' => test()->defaultLanguage->getKey(),
                'order_type_id' => OrderType::factory()
                    ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
                    ->getKey(),
                'payment_type_id' => PaymentType::factory()
                    ->hasAttached(test()->dbTenant, relationship: 'tenants')
                    ->create()
                    ->getKey(),
                'price_list_id' => PriceList::factory()->create()->getKey(),
                'tenant_id' => test()->dbTenant->getKey(),
            ]);
        },
        'orders.{id}.get',
    ],
    'purchase invoice' => [
        fn (): PurchaseInvoice => PurchaseInvoice::factory()->create(),
        'accounting.purchase-invoices.get',
    ],
    'contact' => [
        fn (): Contact => Contact::factory()->create(),
        'contacts.{id?}.get',
    ],
    'address' => [
        fn (): Address => Address::factory()
            ->create(['contact_id' => Contact::factory()->create()->getKey()]),
        'contacts.{id?}.get',
    ],
    'mail' => [
        fn (): Communication => Communication::factory()->create(),
        'contacts.communications.get',
    ],
]);

test('a signed link works without access to the record', function (): void {
    $this->get(URL::temporarySignedRoute('media.show', now()->addMinute(), ['media' => $this->media->getKey()]))
        ->assertOk();
    $this->get(URL::temporarySignedRoute('media.private', now()->addMinute(), [
        'media' => $this->media->getKey(),
        'filename' => $this->media->file_name,
    ]))
        ->assertOk();
});

test('a record of another tenant keeps its files', function (): void {
    $this->user->givePermissionTo('contacts.{id?}.get');
    $this->user->tenants()->sync([$this->dbTenant->getKey()]);
    Context::forget('user_tenant_ids');

    $foreign = Contact::factory()->create();
    $foreign->tenants()->sync([Tenant::factory()->create()->getKey()]);
    $own = Contact::factory()->create();
    $own->tenants()->sync([$this->dbTenant->getKey()]);

    expect(MediaAccess::allows(($this->createMedia)($own)))->toBeTrue()
        ->and(MediaAccess::allows(($this->createMedia)($foreign)))->toBeFalse();
});

test('a file without a record is left to super admins', function (): void {
    $this->user->givePermissionTo(['tasks.{id}.get', 'media.get']);
    $orphan = ($this->createMedia)(null);
    $this->task->delete();

    expect(MediaAccess::allows($orphan))->toBeFalse()
        ->and(MediaAccess::allows($this->media))->toBeFalse();

    $this->user->assignRole(Role::findOrCreate('Super Admin', 'web'));

    expect(MediaAccess::allows($orphan))->toBeTrue()
        ->and(MediaAccess::allows($this->media))->toBeTrue();
});

test('a folder of no record is left to the media page', function (): void {
    $media = ($this->createMedia)(MediaFolder::query()->create(['name' => 'folder']));

    expect(MediaAccess::allows($media))->toBeFalse();

    $this->user->givePermissionTo('media.get');

    expect(MediaAccess::allows($media))->toBeTrue();
});

test('the search leaves out related files of hidden records', function (): void {
    $this->task->update(['name' => 'searchable']);
    $files = fn (): array => $this->postJson(route('search', ['model' => 'task']), [
        'searchFields' => ['name'],
        'whereIn' => [['id', [$this->task->getKey()]]],
        'with' => ['media'],
        'fields' => ['media'],
        'mapping' => ['link' => 'media.0.original_url'],
    ])
        ->assertOk()
        ->json('0');

    expect($files())->media->toBe([])->link->toBeNull();

    $this->user->givePermissionTo('tasks.{id}.get');

    expect($files())->media->toHaveCount(1)->link->toContain($this->media->file_name);
});

test('a comment and a folder follow the record they belong to', function (): void {
    $comment = Comment::factory()->create([
        'model_type' => morph_alias(Task::class),
        'model_id' => $this->task->getKey(),
    ]);
    $folder = MediaFolder::query()->create(['name' => 'folder']);
    $folder->mediaFolderModel()->create([
        'model_type' => morph_alias(Task::class),
        'model_id' => $this->task->getKey(),
    ]);
    $child = MediaFolder::query()->create(['name' => 'child', 'parent_id' => $folder->getKey()]);
    $files = [($this->createMedia)($comment), ($this->createMedia)($child)];

    expect(array_map(MediaAccess::allows(...), $files))->toBe([false, false]);

    $this->user->givePermissionTo('tasks.{id}.get');

    expect(array_map(MediaAccess::allows(...), $files))->toBe([true, true]);
});

test('a mail follows the records it is linked to', function (): void {
    foreach (['mail.get', 'contacts.communications.get'] as $name) {
        Permission::findOrCreate($name, 'web');
    }

    $communication = Communication::factory()->create();
    $communication->communicatables()->create([
        'communicatable_type' => morph_alias(Task::class),
        'communicatable_id' => $this->task->getKey(),
    ]);
    $media = ($this->createMedia)($communication, 'attachments');

    expect(MediaAccess::allows($media))->toBeFalse();

    $this->user->givePermissionTo('tasks.{id}.get');

    expect(MediaAccess::allows($media))->toBeTrue();
});

test('users see their own files, those of others with the user settings only', function (): void {
    $own = ($this->createMedia)($this->user);
    $other = ($this->createMedia)(User::factory()->create(['language_id' => $this->defaultLanguage->getKey()]));

    expect(MediaAccess::allows($own))->toBeTrue()
        ->and(MediaAccess::allows($other))->toBeFalse();

    $this->user->givePermissionTo('settings.users.get');

    expect(MediaAccess::allows($other))->toBeTrue();
});

test('download actions reject files of a hidden record', function (): void {
    $visible = ($this->createMedia)($this->user);
    $actions = [
        fn () => DownloadMedia::make(['id' => $this->media->getKey()])->validate(),
        fn () => DownloadMultipleMedia::make(['media' => [$visible->getKey(), $this->media->getKey()]])->validate(),
        fn () => UpdateMedia::make(['id' => $this->media->getKey(), 'name' => 'renamed'])->validate(),
    ];

    foreach ($actions as $action) {
        expect($action)->toThrow(UnauthorizedException::class);
    }

    $this->user->givePermissionTo('tasks.{id}.get');

    foreach ($actions as $action) {
        expect($action)->not->toThrow(UnauthorizedException::class);
    }
});

test('a folder download rejects a folder of a hidden record', function (): void {
    $folder = MediaFolder::query()->create(['name' => 'folder']);
    $folder->mediaFolderModel()->create([
        'model_type' => morph_alias(Task::class),
        'model_id' => $this->task->getKey(),
    ]);
    $action = fn () => DownloadMultipleMedia::make(['media_folders' => [$folder->getKey()]])->validate();

    expect($action)->toThrow(UnauthorizedException::class);

    $this->user->givePermissionTo('tasks.{id}.get');

    expect($action)->not->toThrow(UnauthorizedException::class);
});

test('a file of a hidden record is neither mailed nor printed', function (): void {
    $printer = Printer::query()->create([
        'name' => 'printer',
        'spooler_name' => 'spooler',
        'media_sizes' => ['A4'],
    ]);
    $actions = [
        fn () => SendMail::make([
            'to' => ['mail@example.com'],
            'subject' => 'subject',
            'html_body' => 'body',
            'attachments' => [['id' => $this->media->getKey(), 'name' => 'file.pdf']],
        ])->validate(),
        fn () => SendMail::make([
            'to' => ['mail@example.com'],
            'subject' => 'subject',
            'html_body' => 'body',
            'attachments' => [$this->media->getKey()],
        ])->validate(),
        fn () => CreatePrintJob::make([
            'media_id' => $this->media->getKey(),
            'printer_id' => $printer->getKey(),
            'size' => 'A4',
        ])->validate(),
    ];

    foreach ($actions as $action) {
        expect($action)->toThrow(UnauthorizedException::class);
    }

    $this->user->givePermissionTo('tasks.{id}.get');

    foreach ($actions as $action) {
        expect($action)->not->toThrow(Exception::class);
    }
});

test('a file of a hidden record is not copied into a purchase invoice', function (): void {
    $action = fn () => CreatePurchaseInvoice::make(['media' => ['id' => $this->media->getKey()]])->validate();

    expect($action)->toThrow(UnauthorizedException::class);

    $this->user->givePermissionTo('tasks.{id}.get');

    expect($action)->toThrow(ValidationException::class);
});

test('a super admin does not get files of a tenant they are not assigned to', function (): void {
    $this->user->assignRole(Role::findOrCreate('Super Admin', 'web'));
    $this->user->tenants()->sync([$this->dbTenant->getKey()]);
    Context::forget('user_tenant_ids');

    $foreign = Contact::factory()->create();
    $foreign->tenants()->sync([Tenant::factory()->create()->getKey()]);

    expect(MediaAccess::allows(($this->createMedia)($foreign)))->toBeFalse();
});

test('the component download does not hand out a link to a hidden file', function (): void {
    Livewire::test(MediaList::class)
        ->call('download', $this->media->getKey())
        ->assertNoRedirect();

    $this->user->givePermissionTo('tasks.{id}.get');

    Livewire::test(MediaList::class)
        ->call('download', $this->media->getKey())
        ->assertRedirect();
});

test('the search returns files of visible records only', function (): void {
    $visible = ($this->createMedia)($this->user);

    $ids = $this->postJson(route('search', ['model' => 'media']), [
        'searchFields' => ['name'],
        'whereIn' => [['id', [$visible->getKey(), $this->media->getKey()]]],
    ])
        ->assertOk()
        ->json('*.id');

    expect($ids)->toBe([$visible->getKey()]);
});

test('many files of one record load the record once', function (): void {
    $this->user->givePermissionTo('tasks.{id}.get');
    $media = collect([$this->media, ($this->createMedia)($this->task), ($this->createMedia)($this->task)]);
    MediaAccess::allows($this->media);

    $this->expectsDatabaseQueryCount(1);

    expect(MediaAccess::filter($media))->toHaveCount(3);
});

test('an application can bind its own rule', function (): void {
    $this->app->bind(MediaAccess::class, get_class(new class() extends MediaAccess
    {
        public static function allows(Media $media): bool
        {
            return true;
        }
    }));

    $this->get('/media/' . $this->media->getKey())->assertOk();
});

test('a mail attachment is addressed by a whole number only', function (mixed $id): void {
    $id = $id === 'nested' ? [$this->media->getKey()] : ($id === 'suffix' ? $this->media->getKey() . 'x' : $id);

    expect(fn () => SendMail::make([
        'to' => ['mail@example.com'],
        'subject' => 'subject',
        'html_body' => 'body',
        'attachments' => [['id' => $id, 'name' => 'file.pdf']],
    ])->validate())
        ->toThrow(ValidationException::class);
})->with(['suffix', 'nested', 'bool' => true]);

test('files picked by the system are sent and printed without access to the record', function (): void {
    expect(SendMail::make([
        'to' => ['mail@example.com'],
        'subject' => 'subject',
        'html_body' => 'body',
        'attachments' => [['id' => $this->media->getKey(), 'name' => 'file.pdf']],
    ])
        ->force()
        ->validate())
        ->toBeInstanceOf(SendMail::class);

    auth()->logout();

    expect(MediaAccess::allowsKeys([$this->media->getKey()]))->toBeTrue();
});

test('the media lists link files of readable records only', function (string $list): void {
    $this->user->givePermissionTo('media.get');

    $row = fn (): array => data_get(
        Livewire::test($list)->call('loadData')->instance()->getDataForTesting(),
        'data.0'
    );
    $url = fn (array $row): string => data_get($row, 'url.raw') ?? data_get($row, 'url');

    expect(data_get($row(), 'original_url'))->toBeNull()
        ->and($url($row()))->toBe(route('icons', ['name' => 'document']));

    Livewire::test($list)
        ->call('edit', $this->media->getKey())
        ->assertForbidden();

    $this->user->givePermissionTo('tasks.{id}.get');

    expect(data_get($row(), 'original_url.raw') ?? data_get($row(), 'original_url'))
        ->toBe($this->media->original_url)
        ->and($url($row()))->not->toBe(route('icons', ['name' => 'document']));
})->with([MediaList::class, MediaGrid::class]);

test('no table exports links to files', function (string $list, array $columns): void {
    config(['queue.default' => 'sync']);
    Storage::fake();
    $this->user->givePermissionTo('media.get', 'tasks.{id}.get');

    Livewire::test($list)
        ->set('enabledCols', $columns)
        ->call('export', $columns, 'csv');

    $files = Storage::allFiles('exports');
    $content = Storage::get($files[0]);

    expect($files)->toHaveCount(1)
        ->and($content)->toContain($this->media->file_name)
        ->and($content)->not->toContain($this->media->original_url);
})->with([
    'column' => [MediaList::class, ['file_name', 'original_url']],
    'placeholder' => [MediaList::class, ['file_name', '{last}']],
    'relation column' => [TaskList::class, ['media.file_name', 'media.original_url']],
    'relation' => [TaskList::class, ['media.file_name', 'media']],
]);

test('no table row links files of a relation', function (array $columns): void {
    $rows = Livewire::test(TaskList::class)
        ->set('enabledCols', $columns)
        ->call('loadData')
        ->instance()
        ->getDataForTesting();

    expect(json_encode($rows, JSON_UNESCAPED_SLASHES))
        ->toContain($this->media->file_name)
        ->not->toContain($this->media->original_url);
})->with([
    'column' => [['media.file_name', 'media.original_url']],
    'relation' => [['media.file_name', 'media']],
]);

test('links are back after a table row was built', function (): void {
    expect(fn () => Media::withoutLinks(fn () => throw new RuntimeException()))
        ->toThrow(RuntimeException::class)
        ->and($this->media->toArray())->toHaveKeys(['original_url', 'preview_url', 'thumb_url']);
});

test('a purchase invoice is created from a readable mail only', function (): void {
    Permission::findOrCreate('contacts.communications.get', 'web');
    $mail = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'mail_account_id' => MailAccount::factory()->create()->getKey(),
    ]);
    ($this->createMedia)($mail, 'attachments');
    $action = fn () => CreatePurchaseInvoiceFromMail::make(['id' => $mail->getKey()])->validate();

    expect($action)->toThrow(UnauthorizedException::class);

    $this->user->givePermissionTo('contacts.communications.get');

    expect($action())->toBeInstanceOf(CreatePurchaseInvoiceFromMail::class);
});

test('a mail is opened from a record by those who may read it only', function (): void {
    [$own, $foreign] = MailAccount::factory()->count(2)->create();
    $this->user->mailAccounts()->attach($own);
    Permission::findOrCreate('contacts.communications.get', 'web');
    $this->user->givePermissionTo(Permission::findOrCreate('mail.get', 'web'));
    [$ownMail, $foreignMail] = collect([$own, $foreign])
        ->map(fn (MailAccount $account): Communication => Communication::factory()->create([
            'communication_type_enum' => 'mail',
            'mail_account_id' => $account->getKey(),
        ]))
        ->all();

    foreach (['edit', 'createPreview', 'delete'] as $method) {
        Livewire::test(CommunicationTab::class, ['modelId' => $this->task->getKey()])
            ->call($method, $foreignMail->getKey())
            ->assertForbidden();
    }

    Livewire::test(CommunicationTab::class, ['modelId' => $this->task->getKey()])
        ->call('edit', $ownMail->getKey())
        ->assertOk()
        ->assertSet('communication.id', $ownMail->getKey());
});

test('employees read their own files', function (): void {
    Permission::findOrCreate('human-resources.employees.{id}.get', 'web');
    $employees = array_map(fn (?int $userId): Employee => app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $userId,
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]), [$this->user->getKey(), null]);

    expect(MediaAccess::allows(($this->createMedia)($employees[0])))->toBeTrue()
        ->and(MediaAccess::allows(($this->createMedia)($employees[1])))->toBeFalse();
});

test('a folder download includes subfolders of readable records only', function (): void {
    $this->user->givePermissionTo('media.get');
    $folder = MediaFolder::query()->create(['name' => 'folder']);
    $child = MediaFolder::query()->create(['name' => 'child', 'parent_id' => $folder->getKey()]);
    $child->mediaFolderModel()->create([
        'model_type' => $this->task->getMorphClass(),
        'model_id' => $this->task->getKey(),
    ]);
    $action = fn (bool $withSubfolders) => DownloadMultipleMedia::make([
        'media_folders' => [$folder->getKey()],
        'with_subfolders' => $withSubfolders,
    ])->validate();

    expect($action(false))->toBeInstanceOf(DownloadMultipleMedia::class)
        ->and(fn () => $action(true))->toThrow(UnauthorizedException::class);

    $this->user->givePermissionTo('tasks.{id}.get');

    expect($action(true))->toBeInstanceOf(DownloadMultipleMedia::class);
});

test('a deleted subfolder does not block a folder download', function (): void {
    $this->user->givePermissionTo('tasks.{id}.get');
    $folder = MediaFolder::query()->create(['name' => 'folder']);
    $folder->mediaFolderModel()->create([
        'model_type' => $this->task->getMorphClass(),
        'model_id' => $this->task->getKey(),
    ]);
    MediaFolder::query()->create(['name' => 'child', 'parent_id' => $folder->getKey()])->delete();

    expect(DownloadMultipleMedia::make(['media_folders' => [$folder->getKey()]])->validate())
        ->toBeInstanceOf(DownloadMultipleMedia::class);
});

test('files are checked when folders are given as well', function (): void {
    $this->user->givePermissionTo('media.get');
    $folder = MediaFolder::query()->create(['name' => 'folder']);

    expect(fn () => DownloadMultipleMedia::make([
        'media' => [$this->media->getKey()],
        'media_folders' => [$folder->getKey()],
    ])->validate())
        ->toThrow(UnauthorizedException::class);
});

test('a customized rule decides everywhere', function (): void {
    Permission::findOrCreate('contacts.communications.get', 'web');
    $this->user->givePermissionTo('contacts.communications.get', 'media.get');
    $mail = Communication::factory()->create(['communication_type_enum' => 'mail']);
    ($this->createMedia)($mail, 'attachments');
    app()->bind(MediaAccess::class, DenyingMediaAccess::class);

    expect(fn () => CreatePurchaseInvoiceFromMail::make(['id' => $mail->getKey()])->validate())
        ->toThrow(UnauthorizedException::class);

    foreach (['edit', 'createPreview', 'delete'] as $method) {
        Livewire::test(CommunicationTab::class, ['modelId' => $this->task->getKey()])
            ->call($method, $mail->getKey())
            ->assertForbidden();
    }
});

class DenyingMediaAccess extends MediaAccess
{
    public static function allowsRecord(?string $modelType, int|string|null $modelId): bool
    {
        return false;
    }
}
