<?php

namespace FluxErp\Models\Pivots;

use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Transaction;
use FluxErp\Traits\Model\HasPackageFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LedgerAccountTransaction extends FluxPivot
{
    use HasPackageFactory;

    public $timestamps = true;

    protected $table = 'ledger_account_transaction';

    protected static function booted(): void
    {
        static::saved(function (LedgerAccountTransaction $ledgerAccountTransaction): void {
            $transaction = $ledgerAccountTransaction->transaction()->withTrashed()->first();

            if ($transaction) {
                if ($ledgerAccountTransaction->is_accepted) {
                    $transaction->is_ignored = false;
                }

                $transaction->calculateBalance()->save();
            }
        });

        static::deleted(function (LedgerAccountTransaction $ledgerAccountTransaction): void {
            $ledgerAccountTransaction->transaction()->withTrashed()->first()?->calculateBalance()->save();
        });
    }

    protected function casts(): array
    {
        return [
            'is_accepted' => 'boolean',
        ];
    }

    // Relations
    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
