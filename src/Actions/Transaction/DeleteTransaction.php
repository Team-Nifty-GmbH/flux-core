<?php

namespace FluxErp\Actions\Transaction;

use FluxErp\Actions\ContactBankConnection\CalculateContactBankConnectionBalance;
use FluxErp\Actions\DispatchableFluxAction;
use FluxErp\Contracts\SupportsBulkExecution;
use FluxErp\Models\Order;
use FluxErp\Models\Pivots\LedgerAccountTransaction;
use FluxErp\Models\Pivots\LoanInstallmentTransaction;
use FluxErp\Models\Transaction;
use FluxErp\Rulesets\Transaction\DeleteTransactionRuleset;
use FluxErp\Traits\Action\LocksCreditAccount;
use Illuminate\Validation\ValidationException;

class DeleteTransaction extends DispatchableFluxAction implements SupportsBulkExecution
{
    use LocksCreditAccount;

    public static function models(): array
    {
        return [Transaction::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteTransactionRuleset::class;
    }

    public function performAction(): ?bool
    {
        $creditAccountId = $this->lockCreditAccount($this->getData('id'));

        $transaction = resolve_static(Transaction::class, 'query')
            ->whereKey($this->getData('id'))
            ->lockForUpdate()
            ->first();

        $orderIds = $transaction->orderTransactions()
            ->distinct()
            ->pluck('order_id');

        $transaction->orderTransactions()->delete();
        // Deleted one by one, their model events recalculate the installment and the loan.
        $transaction->ledgerAccountTransactions()
            ->get()
            ->each(fn (LedgerAccountTransaction $assignment) => $assignment->delete());
        $transaction->loanInstallmentTransactions()
            ->get()
            ->each(fn (LoanInstallmentTransaction $assignment) => $assignment->delete());
        $deleted = $transaction->delete();

        if (! is_null($creditAccountId)) {
            CalculateContactBankConnectionBalance::make([
                'id' => $creditAccountId,
            ])
                ->validate()
                ->execute();
        }

        resolve_static(Order::class, 'query')
            ->withTrashed()
            ->whereKey($orderIds)
            ->lockForUpdate()
            ->get()
            ->each(function (Order $order): void {
                $order->calculatePaymentState()->save();
            });

        return $deleted;
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(Transaction::class, 'query')
            ->whereKey($this->getData('id'))
            ->whereRelation('bankConnection', 'is_cash_book', true)
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'id' => ['A booking of a cash book cannot be deleted. Correct it with a counter booking.'],
            ])
                ->errorBag('deleteTransaction');
        }
    }
}
