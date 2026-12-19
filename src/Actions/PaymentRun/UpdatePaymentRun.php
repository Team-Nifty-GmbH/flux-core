<?php

namespace FluxErp\Actions\PaymentRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentRun;
use FluxErp\Rulesets\PaymentRun\UpdatePaymentRunRuleset;
use FluxErp\States\Order\PaymentState\InPayment;
use FluxErp\States\Order\PaymentState\Open;
use FluxErp\States\PaymentRun\Discarded;
use FluxErp\States\PaymentRun\NotSuccessful;
use FluxErp\States\PaymentRun\Open as OpenPaymentRun;
use FluxErp\States\PaymentRun\Pending;
use FluxErp\States\PaymentRun\Successful;
use Illuminate\Database\Eloquent\Model;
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
        }

        return $payment->withoutRelations()->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if ($this->getData('state') !== Pending::$name) {
            return;
        }

        $paymentRun = resolve_static(PaymentRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        if (! $paymentRun->state instanceof OpenPaymentRun) {
            return;
        }

        // Payments may have arrived since the run was created
        $orders = $paymentRun->orders()
            ->withPivot('amount')
            ->get(['orders.id', 'orders.balance']);

        foreach ($orders as $order) {
            $amount = $order->pivot->amount;
            $balance = bcround($order->balance ?? 0, 2);

            if (bccomp($amount, 0, 2) !== bccomp($balance, 0, 2)
                || bccomp(bcabs($amount), bcabs($balance), 2) === 1
            ) {
                throw ValidationException::withMessages([
                    'state' => ['The amount of an order exceeds its open balance.'],
                ])->errorBag('updatePaymentRun');
            }
        }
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

        $paymentRun->orders()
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
}
