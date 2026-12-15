<?php

use FluxErp\Models\LoanInstallment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;

return new class() extends Migration
{
    /**
     * is_paid was never written from the repayments. Installments without an accepted
     * repayment keep their flag: a hand set is_paid is all there is to go on for them.
     */
    public function up(): void
    {
        resolve_static(LoanInstallment::class, 'query')
            ->whereHas('transactions', fn (Builder $query) => $query->where('loan_installment_transaction.is_accepted', true))
            ->chunkById(500, function ($installments): void {
                foreach ($installments as $installment) {
                    if ($installment->syncIsPaid()->wasChanged('is_paid')) {
                        $installment->recalculateLoan();
                    }
                }
            });
    }

    public function down(): void {}
};
