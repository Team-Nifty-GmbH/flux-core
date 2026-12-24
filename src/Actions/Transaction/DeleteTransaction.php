<?php

namespace FluxErp\Actions\Transaction;

use FluxErp\Actions\ContactBankConnection\CalculateContactBankConnectionBalance;
use FluxErp\Actions\DispatchableFluxAction;
use FluxErp\Contracts\SupportsBulkExecution;
use FluxErp\Models\Order;
use FluxErp\Models\Transaction;
use FluxErp\Rulesets\Transaction\DeleteTransactionRuleset;
use Illuminate\Validation\ValidationException;

class DeleteTransaction extends DispatchableFluxAction implements SupportsBulkExecution
{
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
        $transaction = resolve_static(Transaction::class, 'query')
            ->whereKey($this->getData('id'))
            ->lockForUpdate()
            ->first();

        $orderIds = $transaction->orderTransactions()
            ->distinct()
            ->pluck('order_id');

        $transaction->orderTransactions()->delete();
        // Deleted one by one, their model events recalculate the installment and the loan.
        $transaction->ledgerAccountTransactions()->get()->each->delete();
        $transaction->loanInstallmentTransactions()->get()->each->delete();
        $deleted = $transaction->delete();

        if ($transaction->contact_bank_connection_id) {
            CalculateContactBankConnectionBalance::make([
                'id' => $transaction->contact_bank_connection_id,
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
