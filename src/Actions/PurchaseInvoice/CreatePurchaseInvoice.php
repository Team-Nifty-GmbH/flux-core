<?php

namespace FluxErp\Actions\PurchaseInvoice;

use Exception;
use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Actions\PurchaseInvoicePosition\CreatePurchaseInvoicePosition;
use FluxErp\Contracts\HandlesSharedFiles;
use FluxErp\Models\Media;
use FluxErp\Models\Order;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\Tag;
use FluxErp\Models\Tenant;
use FluxErp\Rules\MediaSource;
use FluxErp\Rulesets\PurchaseInvoice\CreatePurchaseInvoiceRuleset;
use FluxErp\Support\MediaLibrary\MediaAccess;
use FluxErp\Traits\Action\HasSharedFileDefaults;
use FluxErp\Traits\Action\ValidatesForeignBankAccount;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use SplFileInfo;

class CreatePurchaseInvoice extends FluxAction implements HandlesSharedFiles
{
    use HasSharedFileDefaults, ValidatesForeignBankAccount;

    protected bool $force = false;

    public static function models(): array
    {
        return [PurchaseInvoice::class];
    }

    protected static function acceptedMimeTypes(): array
    {
        return [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'application/xml',
            'text/xml',
        ];
    }

    protected function getRulesets(): string|array
    {
        return CreatePurchaseInvoiceRuleset::class;
    }

    public function handleSharedFiles(array $files): ?string
    {
        $exceptions = [];
        $created = 0;

        foreach ($files as $file) {
            try {
                static::make(['media' => $file])
                    ->validate()
                    ->execute();

                $created++;
            } catch (ValidationException $e) {
                $exceptions[] = $e;
            }
        }

        if (! $created && $exceptions) {
            throw $exceptions[0];
        }

        return route('accounting.purchase-invoices', absolute: false);
    }

    // for files the system picked itself, never for ids from a request
    public function force(bool $force = true): static
    {
        $this->force = $force;

        return $this;
    }

    public function performAction(): PurchaseInvoice
    {
        $tags = Arr::pull($this->data, 'tags');
        $file = Arr::pull($this->data, 'media');
        $positions = Arr::pull($this->data, 'purchase_invoice_positions', []);
        $this->data['invoice_date'] = data_get($this->data, 'invoice_date') ?? now()->format('Y-m-d');

        $purchaseInvoice = app(PurchaseInvoice::class, ['attributes' => $this->data]);
        $purchaseInvoice->save();

        foreach ($positions as $position) {
            CreatePurchaseInvoicePosition::make($position + ['purchase_invoice_id' => $purchaseInvoice->id])
                ->validate()
                ->execute();
        }

        if (data_get($file, 'id')) {
            $media = resolve_static(Media::class, 'query')
                ->whereKey(data_get($file, 'id'))
                ->first()
                ->copy($purchaseInvoice, 'purchase_invoice');
        } else {
            $media = UploadMedia::make([
                'model_type' => app(PurchaseInvoice::class)->getMorphClass(),
                'model_id' => $purchaseInvoice->id,
                'media' => $file,
                'collection_name' => 'purchase_invoice',
            ])
                ->force()
                ->validate()
                ->execute();
        }

        $purchaseInvoice->media_id = $media->id;
        $purchaseInvoice->save();

        if ($tags) {
            $purchaseInvoice->attachTags(
                resolve_static(Tag::class, 'query')->whereKey($tags)->get()
            );
        }

        return $purchaseInvoice->fresh();
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeForeignBankAccount();

        $this->data['tenant_id'] ??= resolve_static(Tenant::class, 'default')?->getKey();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->validateForeignBankAccount();

        $errors = [];
        $media = data_get($this->data, 'media');

        if (
            ! $this->force
            && data_get($media, 'id')
            && ! resolve_static(MediaAccess::class, 'allowsKeys', ['keys' => [data_get($media, 'id')]])
        ) {
            throw UnauthorizedException::forPermissions(['action.' . static::name()]);
        }

        $existingMedia = data_get($media, 'id')
            ? resolve_static(Media::class, 'query')
                ->whereKey(data_get($media, 'id'))
                ->first()
            : null;
        // A path or, as remote disks have no local path, the stream of an existing media
        $file = match (true) {
            resolve_static(MediaSource::class, 'isStagedPath', ['path' => $media]) => $media,
            is_a($media, SplFileInfo::class) => $media->getRealPath(),
            (bool) $existingMedia => rescue(fn () => $existingMedia->stream(), report: false),
            default => null,
        };

        $acceptedMimeTypes = app(PurchaseInvoice::class)
            ->getMediaCollection('purchase_invoice')
            ->acceptsMimeTypes;

        if (
            ($existingMedia && ! $file)
            || ($file && ! in_array(mime_content_type($file), $acceptedMimeTypes, true))
        ) {
            $errors['media'] = ['Media is not a valid file'];
        }

        try {
            $this->data['hash'] = match (true) {
                (bool) $existingMedia => $existingMedia->contentHash(),
                (bool) $file => md5_file($file),
                default => null,
            };

            Validator::make(
                $this->data,
                ['hash' => 'required|string|unique:purchase_invoices,hash'],
                ['hash.unique' => __('This file has already been uploaded as a purchase invoice.')]
            )
                ->validate();
        } catch (Exception|ValidationException $e) {
            if ($e instanceof ValidationException) {
                $errors += $e->errors();
            } else {
                $errors += [
                    'media' => ['Media is not a valid file'],
                ];
            }
        }

        if (
            data_get($this->data, 'invoice_number')
            && data_get($this->data, 'contact_id')
            && data_get($this->data, 'tenant_id')
        ) {
            if (resolve_static(Order::class, 'query')
                ->where('tenant_id', $this->data['tenant_id'])
                ->where('invoice_number', $this->data['invoice_number'])
                ->where('contact_id', $this->data['contact_id'])
                ->exists()
            ) {
                $errors += [
                    'invoice_number' => [__('validation.unique', ['attribute' => 'invoice_number'])],
                ];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag('createPurchaseInvoice');
        }
    }
}
