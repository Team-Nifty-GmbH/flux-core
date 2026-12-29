<?php

namespace FluxErp\Models;

use FluxErp\Mail\ImapMessageBuilder;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasParentChildRelations;
use FluxErp\Traits\Model\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MailFolder extends FluxModel
{
    use HasPackageFactory, HasParentChildRelations, HasUuid;

    protected static function booted(): void
    {
        static::saved(function (MailFolder $mailFolder): void {
            foreach (['is_junk', 'is_sent', 'is_trash'] as $flag) {
                if (! $mailFolder->{$flag}
                    || (! $mailFolder->wasChanged($flag) && ! $mailFolder->wasRecentlyCreated)
                ) {
                    continue;
                }

                resolve_static(MailFolder::class, 'query')
                    ->whereKeyNot($mailFolder->getKey())
                    ->where('mail_account_id', $mailFolder->mail_account_id)
                    ->where($flag, true)
                    ->update([$flag => false]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'can_create_lead' => 'boolean',
            'can_create_purchase_invoice' => 'boolean',
            'can_create_ticket' => 'boolean',
            'is_active' => 'boolean',
            'is_junk' => 'boolean',
            'is_sent' => 'boolean',
            'is_trash' => 'boolean',
        ];
    }

    // Relations
    public function mailAccount(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class);
    }

    public function mailMessages(): HasMany
    {
        return $this->hasMany(Communication::class);
    }

    public function purchaseInvoiceMailFolder(): BelongsTo
    {
        return $this->belongsTo(MailFolder::class, 'purchase_invoice_mail_folder_id');
    }

    // Public methods
    public function messages(): ImapMessageBuilder
    {
        return app(ImapMessageBuilder::class, ['folder' => $this]);
    }
}
