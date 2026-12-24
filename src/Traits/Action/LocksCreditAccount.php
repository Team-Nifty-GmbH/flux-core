<?php

namespace FluxErp\Traits\Action;

use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Transaction;

trait LocksCreditAccount
{
    /**
     * Locks the credit account of a booking before the booking itself is locked or written, the same
     * order CreateTransaction uses. Returns null when the booking has no live credit account, its
     * balance is not recalculated then.
     */
    protected function lockCreditAccount(int $transactionId): ?int
    {
        $contactBankConnectionId = resolve_static(Transaction::class, 'query')
            ->whereKey($transactionId)
            ->value('contact_bank_connection_id');

        if (is_null($contactBankConnectionId)) {
            return null;
        }

        return resolve_static(ContactBankConnection::class, 'query')
            ->whereKey($contactBankConnectionId)
            ->where('is_credit_account', true)
            ->lockForUpdate()
            ->value('id');
    }
}
