<?php

namespace FluxErp\Actions\PaymentRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Jobs\Accounting\SendPaymentAdviceJob;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentRun;
use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Rulesets\PaymentRun\UpdatePaymentRunRuleset;
use FluxErp\Settings\AccountingSettings;
use FluxErp\States\Order\PaymentState\InPayment;
use FluxErp\States\Order\PaymentState\Open;
use FluxErp\States\PaymentRun\Discarded;
use FluxErp\States\PaymentRun\NotSuccessful;
use FluxErp\States\PaymentRun\Open as OpenPaymentRun;
use FluxErp\States\PaymentRun\Pending;
use FluxErp\States\PaymentRun\Successful;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdatePaymentRun extends FluxAction
{
    public static function models(): array
    {
        return [PaymentRun::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdatePaymentRunRuleset::class;
    }

    public function performAction(): Model
    {
        $payment = resolve_static(PaymentRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        $oldState = $payment->state?->getValue();

        $payment->fill($this->data);
        $payment->save();

        $newState = $payment->state?->getValue();

        if ($oldState !== $newState && $newState) {
            $this->propagateStateToOrders($payment, $newState);
            $this->sendPaymentAdvices($payment, $oldState, $newState);
        }

        return $payment->withoutRelations()->fresh();
    }

    protected function propagateStateToOrders(PaymentRun $paymentRun, string $newState): void
    {
        $targetState = match (true) {
            in_array($newState, [Pending::$name, Successful::$name]) => InPayment::class,
            in_array($newState, [NotSuccessful::$name, Discarded::$name]) => Open::class,
            default => null,
        };

        if (! $targetState) {
            return;
        }

        // The state applies to all orders of the run, no matter which tenants the user may see
        $paymentRun->orders()
            ->withoutGlobalScope(UserTenantScope::class)
            ->whereIntegerNotInRaw('orders.id', $paymentRun->settledPositionOrderIds())
            ->each(function (Order $order) use ($targetState): void {
                if ($order->payment_state->canTransitionTo($targetState)) {
                    $order->payment_state->transitionTo($targetState);

                    // Back from a run the order may still be partially paid
                    if ($targetState === Open::class) {
                        $order->calculatePaymentState()->save();
                    }
                }
            });
    }

    protected function sendPaymentAdvices(PaymentRun $paymentRun, ?string $oldState, string $newState): void
    {
        if (! app(AccountingSettings::class)->auto_send_payment_advice) {
            return;
        }

        if ($paymentRun->payment_run_type_enum !== PaymentRunTypeEnum::MoneyTransfer) {
            return;
        }

        $enteredPayment = in_array($newState, [Pending::$name, Successful::$name], true);
        $wasAlreadyInPayment = in_array($oldState, [Pending::$name, Successful::$name], true);

        if (! $enteredPayment || $wasAlreadyInPayment) {
            return;
        }

        $jobs = $paymentRun->positions()
            ->where('amount', '!=', 0)
            ->pluck('id')
            ->map(fn (int $positionId) => app(SendPaymentAdviceJob::class, ['positionId' => $positionId]))
            ->all();

        if (! $jobs) {
            return;
        }

        DB::afterCommit(fn () => Bus::monitoredBatch($jobs)
            ->name(__('Payment Advices'))
            ->allowFailures()
            ->dispatch());
    }

    protected function validateData(): void
    {
        parent::validateData();

        // A state change records the answer of the bank and is never refused
        if ($this->getData('state') && $this->getData('state') !== OpenPaymentRun::$name) {
            return;
        }

        $paymentRun = resolve_static(PaymentRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        // Sent runs wait for the bank, every other run may be sent (again)
        if ($paymentRun->isSentToBank()) {
            // Opening it again would release its orders for a second payment
            if ($this->getData('state')) {
                throw ValidationException::withMessages([
                    'state' => ['The payment run was already sent to the bank.'],
                ])
                    ->errorBag('updatePaymentRun');
            }

            return;
        }

        // Payments or other runs may have come up since the run was created, check before it is sent
        $invoiceNumbers = $paymentRun->orders()
            ->withoutGlobalScope(UserTenantScope::class)
            ->whereIntegerNotInRaw('orders.id', $paymentRun->settledPositionOrderIds())
            ->withPivot('amount')
            ->withExists([
                'paymentRuns as in_other_active_payment_run' => fn (Builder $query) => $query
                    ->whereKeyNot($paymentRun->getKey())
                    ->whereIn('state', [OpenPaymentRun::$name, Pending::$name])
                    ->where('order_payment_run.is_settled', false),
            ])
            ->get(['orders.id', 'orders.invoice_number', 'orders.balance'])
            ->filter(function (Order $order): bool {
                $amount = $order->pivot->amount;
                $balance = bcround($order->balance ?? 0, 2);

                return $order->in_other_active_payment_run
                    || bccomp($amount, 0, 2) !== bccomp($balance, 0, 2)
                    || bccomp(bcabs($amount), bcabs($balance), 2) === 1;
            })
            ->pluck('invoice_number');

        if ($invoiceNumbers->isNotEmpty()) {
            throw ValidationException::withMessages([
                'orders' => [
                    __(
                        'The amount exceeds the open balance or the order is in another payment run: :invoice_numbers',
                        ['invoice_numbers' => $invoiceNumbers->implode(', ')]
                    ),
                ],
            ])
                ->errorBag('updatePaymentRun');
        }
    }
}
