<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Actions\PurchaseInvoice\BlockPurchaseInvoiceFile;
use FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice;
use FluxErp\Actions\PurchaseInvoice\UpdatePurchaseInvoice;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\Forms\ContactForm;
use FluxErp\Livewire\Forms\MediaUploadForm;
use FluxErp\Livewire\Forms\PurchaseInvoiceForm;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Models\VatRate;
use FluxErp\Support\Livewire\Attributes\DataTableForm;
use FluxErp\Traits\Livewire\WithDocumentScanning;
use FluxErp\Traits\Livewire\WithFilePond;
use FluxErp\Traits\Livewire\WithFileUploads;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Illuminate\View\ComponentAttributeBag;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Spatie\Permission\Exceptions\UnauthorizedException;
use TeamNiftyGmbH\DataTable\Htmlables\DataTableButton;

class PurchaseInvoiceList extends BaseDataTable
{
    use WithDocumentScanning, WithFilePond, WithFileUploads;

    #[Locked]
    public ?int $assignToOrderId = null;

    public bool $positiveEmptyState = true;

    public bool $autoOpenEditModal = false;

    public array $enabledCols = [
        'url',
        'media.file_name',
        'contact.invoice_address.name',
        'tags.name',
    ];

    public array $formatters = [
        'url' => 'image',
    ];

    public ?string $includeBefore = 'flux::livewire.accounting.purchase-invoice-list.include-before';

    public MediaUploadForm $mediaForm;

    public PurchaseInvoiceForm $purchaseInvoiceForm;

    #[DataTableForm(
        only: [
            'country_id',
            'language_id',
            'tenant_id',
            'company',
            'title',
            'salutation',
            'firstname',
            'lastname',
            'zip',
            'city',
            'street',
            'email_primary',
            'phone',
            'phone_mobile',
            'record_origin_id',
        ],
        saveMethod: 'saveContact',
    )]
    public ContactForm $createContactForm;

    protected string $model = PurchaseInvoice::class;

    public function mount(): void
    {
        parent::mount();

        $id = session()->pull('open_purchase_invoice_id');
        if (! $id) {
            return;
        }

        $purchaseInvoice = resolve_static(PurchaseInvoice::class, 'query')
            ->whereKey($id)
            ->first();

        if (! $purchaseInvoice) {
            return;
        }

        $this->fillEditFormFromPurchaseInvoice($purchaseInvoice);
        $this->autoOpenEditModal = true;
    }

    protected function getTableActions(): array
    {
        return [
            DataTableButton::make()
                ->color('indigo')
                ->text(__('Upload'))
                ->when(fn () => resolve_static(UploadMedia::class, 'canPerformAction', [false])
                    && resolve_static(CreatePurchaseInvoice::class, 'canPerformAction', [false])
                )
                ->xOnClick(<<<'JS'
                    $tsui.open.modal('bulk-pdf-upload-modal')
                JS),
        ];
    }

    protected function getRowActions(): array
    {
        return [
            DataTableButton::make()
                ->icon('no-symbol')
                ->color('red')
                ->text(__('Block File'))
                ->when(fn () => resolve_static(BlockPurchaseInvoiceFile::class, 'canPerformAction', [false]))
                ->attributes([
                    'x-show' => '! record.order_id',
                    'x-cloak' => true,
                    'wire:flux-confirm.type.error' => __('Block this file? It will be deleted and never stored again.'),
                    'wire:click' => 'blockFile(record.id)',
                ]),
        ];
    }

    #[Renderless]
    public function blockFile(int $purchaseInvoiceId): bool
    {
        try {
            BlockPurchaseInvoiceFile::make(['id' => $purchaseInvoiceId])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->loadData();

        return true;
    }

    #[Renderless]
    public function delete(): bool
    {
        try {
            $this->purchaseInvoiceForm->delete();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->purchaseInvoiceForm);

            return false;
        }

        $this->loadData();

        return true;
    }

    #[Renderless]
    public function edit(?PurchaseInvoice $purchaseInvoice = null): void
    {
        $this->purchaseInvoiceForm->reset();
        $this->mediaForm->reset();

        if ($purchaseInvoice?->exists) {
            $this->fillEditFormFromPurchaseInvoice($purchaseInvoice);
        }

        $this->refreshAssignableOrders();

        $this->js(<<<'JS'
            $tsui.open.modal('edit-purchase-invoice-modal');
        JS);
    }

    #[Renderless]
    public function resetEditForm(): void
    {
        $this->resetErrorBag();
        $this->purchaseInvoiceForm->reset();
        $this->mediaForm->reset();
        $this->reset('assignToOrderId');

        $this->refreshAssignableOrders();
    }

    #[Renderless]
    public function fillFromSelectedContact(Contact $contact): void
    {
        $bankConnection = $contact->contactBankConnections()->latest()->first();
        $this->purchaseInvoiceForm->approval_user_id ??= $contact->approval_user_id;
        $this->purchaseInvoiceForm->payment_type_id ??= $contact->purchase_payment_type_id ?? $contact->payment_type_id;
        $this->purchaseInvoiceForm->currency_id = $contact->currency_id
            ?? resolve_static(Currency::class, 'default')?->getKey();
        $this->purchaseInvoiceForm->tenant_id = $contact->getTenantId();

        $this->purchaseInvoiceForm->lay_out_user_id = null;
        $this->purchaseInvoiceForm->account_holder = $bankConnection?->account_holder;
        $this->purchaseInvoiceForm->bank_name = $bankConnection?->bank_name;
        $this->purchaseInvoiceForm->bic = $bankConnection?->bic;
        $this->purchaseInvoiceForm->iban = $bankConnection?->iban;
        $this->purchaseInvoiceForm->account_number = $bankConnection?->account_number;
        $this->purchaseInvoiceForm->bank_code = $bankConnection?->bank_code;
        $this->purchaseInvoiceForm->bank_country_id = $bankConnection?->bank_country_id;

        $this->purchaseInvoiceForm->findMostUsedLedgerAccountId();

        $this->refreshAssignableOrders();
    }

    #[Renderless]
    public function fillFromLayOutUser(?int $userId = null): void
    {
        if (! resolve_static(CreatePurchaseInvoice::class, 'canPerformAction', [false])
            && ! resolve_static(UpdatePurchaseInvoice::class, 'canPerformAction', [false])
        ) {
            return;
        }

        $user = is_null($userId)
            ? null
            : resolve_static(User::class, 'query')
                ->whereKey($userId)
                ->where('is_active', true)
                ->first(['id', 'iban', 'account_holder', 'bank_name', 'bic']);

        $this->purchaseInvoiceForm->iban = $user?->iban;
        $this->purchaseInvoiceForm->account_holder = $user?->account_holder;
        $this->purchaseInvoiceForm->bank_name = $user?->bank_name;
        $this->purchaseInvoiceForm->bic = $user?->bic;
        $this->purchaseInvoiceForm->account_number = null;
        $this->purchaseInvoiceForm->bank_code = null;
        $this->purchaseInvoiceForm->bank_country_id = null;
    }

    #[Renderless]
    public function showCreateContactModal(): void
    {
        $this->createContactForm->reset();

        $this->modalOpen('contact-form-modal');
    }

    #[Renderless]
    public function saveContact(): bool
    {
        try {
            $this->createContactForm->save();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->createContactForm);

            return false;
        }

        $this->purchaseInvoiceForm->contact_id = $this->createContactForm->id;
        $this->fillFromSelectedContact(
            resolve_static(Contact::class, 'query')->whereKey($this->createContactForm->id)->first()
        );

        return true;
    }

    #[Renderless]
    public function refreshAssignableOrders(): void
    {
        $this->dispatch(
            'assignable-orders.load',
            contactId: $this->purchaseInvoiceForm->contact_id,
            invoiceTotal: $this->purchaseInvoiceForm->total_gross_price,
        );
    }

    #[Renderless]
    #[On('assignable-orders.selected')]
    public function assignableOrderSelected(?int $orderId = null): void
    {
        $this->assignToOrderId = $orderId;
    }

    #[Renderless]
    public function finish(): bool
    {
        try {
            $this->purchaseInvoiceForm->finish($this->assignToOrderId);
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->purchaseInvoiceForm);

            return false;
        }

        $this->reset('assignToOrderId');
        $this->refreshAssignableOrders();
        $this->loadData();

        return true;
    }

    public function mountStoresSettings(): void
    {
        parent::mountStoresSettings();

        if (! $this->userFilters) {
            $this->userFilters = [
                [
                    [
                        'column' => 'order_id',
                        'operator' => 'is null',
                        'value' => null,
                    ],
                ],
            ];
        }
    }

    #[Renderless]
    public function processBulkUpload(array $tempFileNames): bool
    {
        if (! $tempFileNames) {
            $this->toast()
                ->error(__('Please select at least one PDF file.'))
                ->send();

            return false;
        }

        $filesToProcess = array_filter($this->files, function (TemporaryUploadedFile $file) use ($tempFileNames) {
            return in_array($file->getFilename(), $tempFileNames);
        });

        if (! $filesToProcess) {
            $this->toast()
                ->error(__('No valid files found for upload.'))->send();

            return false;
        }

        $successCount = 0;
        $errorCount = 0;

        foreach ($filesToProcess as $file) {
            try {
                $this->purchaseInvoiceForm->reset();
                $this->purchaseInvoiceForm->media = $file;
                $this->purchaseInvoiceForm->save();

                $successCount++;
            } catch (ValidationException|UnauthorizedException $e) {
                exception_to_notifications($e, $this);

                $errorCount++;
            }
        }

        $this->files = [];
        $this->loadData();

        if ($successCount > 0) {
            $this->toast()
                ->success(__(':count PDF(s) successfully uploaded.', ['count' => $successCount]))
                ->send();
        }

        if ($errorCount > 0) {
            $this->toast()
                ->error(__(':count PDF(s) could not be uploaded.', ['count' => $errorCount]))
                ->send();
        }

        return $successCount > 0;
    }

    #[Renderless]
    public function save(): bool
    {
        $this->purchaseInvoiceForm->media = $this->mediaForm->uploadedFile[0] ?? null;
        try {
            $this->purchaseInvoiceForm->save();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->purchaseInvoiceForm);

            return false;
        }

        $this->loadData();

        return true;
    }

    protected function fillEditFormFromPurchaseInvoice(PurchaseInvoice $purchaseInvoice): void
    {
        $purchaseInvoice->loadMissing(['purchaseInvoicePositions', 'invoice']);
        $this->purchaseInvoiceForm->fill($purchaseInvoice);
        $this->purchaseInvoiceForm->mediaUrl = $purchaseInvoice->getFirstMediaUrl('purchase_invoice')
            ?: $purchaseInvoice->invoice->getUrl();
        $this->purchaseInvoiceForm->findMostUsedLedgerAccountId();
    }

    protected function getScannedDocumentAction(): string
    {
        return CreatePurchaseInvoice::class;
    }

    protected function getBuilder(Builder $builder): Builder
    {
        return $builder
            ->addSelect('purchase_invoices.order_id')
            ->with(['media', 'invoice']);
    }

    protected function getLayout(): string
    {
        return 'tall-datatables::layouts.grid';
    }

    protected function getReturnKeys(): array
    {
        return array_merge(parent::getReturnKeys(), ['order_id']);
    }

    protected function getRowAttributes(): ComponentAttributeBag
    {
        return new ComponentAttributeBag(
            [
                'wire:click' => <<<'JS'
                    edit(record.id)
                JS,
                'class' => 'cursor-pointer',
            ]
        );
    }

    protected function getViewData(): array
    {
        $purchaseOrderTypes = array_filter(
            OrderTypeEnum::cases(),
            fn (OrderTypeEnum $orderTypeEnum) => $orderTypeEnum->isPurchase()
        );

        return array_merge(
            parent::getViewData(),
            [
                'tenants' => resolve_static(Tenant::class, 'query')->get(['id', 'name'])->toArray(),
                'currencies' => resolve_static(Currency::class, 'query')
                    ->get(['id', 'name', 'iso'])
                    ->toArray(),
                'orderTypes' => resolve_static(OrderType::class, 'query')
                    ->whereIn('order_type_enum', $purchaseOrderTypes)
                    ->where('is_active', true)
                    ->ordered()
                    ->get(['id', 'name'])
                    ->toArray(),
                'paymentTypes' => resolve_static(PaymentType::class, 'query')
                    ->where('is_purchase', true)
                    ->get(['id', 'name', 'requires_manual_transfer'])
                    ->toArray(),
                'vatRates' => resolve_static(VatRate::class, 'query')
                    ->where('is_purchase', true)
                    ->get(['id', 'name', 'rate_percentage'])
                    ->toArray(),
            ]
        );
    }

    protected function augmentItemArray(array &$itemArray, Model $item): void
    {
        $media = $item->media->first() ?? $item->invoice;
        if ($media?->hasGeneratedConversion('thumb_400x400')) {
            $itemArray['url'] = $media?->getUrl('thumb_400x400');
        } else {
            $itemArray['url'] = $media?->getUrl();
        }

        $itemArray['media.file_name'] = $media?->file_name;
        $itemArray['order_id'] = $item->order_id;
    }
}
