<?php

namespace FluxErp\Traits\Action;

use FluxErp\Actions\LedgerBooking\CreateLedgerBooking;
use FluxErp\Models\FixedAssetDepreciation;
use FluxErp\Models\LedgerBooking;
use Illuminate\Support\Str;

trait ReversesFixedAssetBookings
{
    protected function reverseDepreciation(FixedAssetDepreciation $depreciation): bool
    {
        $this->reverseLedgerBooking($depreciation->ledgerBooking);

        return $depreciation->ledgerBooking()
            ->dissociate()
            ->save();
    }

    protected function reverseLedgerBooking(LedgerBooking $ledgerBooking): LedgerBooking
    {
        return CreateLedgerBooking::make([
            'tenant_id' => $ledgerBooking->tenant_id,
            'credit_ledger_account_id' => $ledgerBooking->debit_ledger_account_id,
            'debit_ledger_account_id' => $ledgerBooking->credit_ledger_account_id,
            'source_type' => $ledgerBooking->source_type,
            'source_id' => $ledgerBooking->source_id,
            'amount' => $ledgerBooking->getRawOriginal('amount'),
            'booking_date' => now()->toDateString(),
            'booking_text' => Str::limit(
                trim(__('Counter Booking') . ' ' . $ledgerBooking->booking_text),
                255,
                ''
            ),
        ])
            ->validate()
            ->execute();
    }
}
