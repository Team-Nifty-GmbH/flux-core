<?php

namespace FluxErp\Actions\PaymentRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentRun;
use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Rulesets\PaymentRun\DeletePaymentRunRuleset;
use FluxErp\States\Order\PaymentState\Open;
use Illuminate\Validation\ValidationException;

class DeletePaymentRun extends FluxAction
{
    public static function models(): array
    {
        return [PaymentRun::class];
    }

    protected function getRulesets(): string|array
    {
        return DeletePaymentRunRuleset::class;
    }

    public function performAction(): ?bool
    {
        $paymentRun = resolve_static(PaymentRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        // The run covers all of its orders, no matter which tenants the user may see
        $paymentRun->orders()
            ->withoutGlobalScope(UserTenantScope::class)
            ->whereIntegerNotInRaw('orders.id', $paymentRun->settledPositionOrderIds())
            ->each(function (Order $order): void {
                if ($order->payment_state->canTransitionTo(Open::class)) {
                    $order->payment_state->transitionTo(Open::class);
                    $order->calculatePaymentState()->save();
                }
            });

        return $paymentRun->delete();
    }

    protected function validateData(): void
    {
        parent::validateData();

        // Deleting a run the bank has or had would open its orders for a second payment
        if (resolve_static(PaymentRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->first(['id', 'state'])
            ->isSentToBank()
        ) {
            throw ValidationException::withMessages([
                'state' => ['The payment run was already sent to the bank.'],
            ])
                ->errorBag('deletePaymentRun');
        }
    }
}
