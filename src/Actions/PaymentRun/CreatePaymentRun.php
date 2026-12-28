<?php

namespace FluxErp\Actions\PaymentRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentRun;
use FluxErp\Rulesets\PaymentRun\CreatePaymentRunRuleset;
use FluxErp\States\Order\PaymentState\InOpenPaymentRun;
use FluxErp\States\PaymentRun\Open;
use FluxErp\States\PaymentRun\Pending;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class CreatePaymentRun extends FluxAction
{
    public static function models(): array
    {
        return [PaymentRun::class];
    }

    protected function getRulesets(): string|array
    {
        return CreatePaymentRunRuleset::class;
    }

    public function performAction(): Model
    {
        $orders = Arr::pull($this->data, 'orders');

        $orderModels = resolve_static(Order::class, 'query')
            ->whereKey(array_column($orders, 'order_id'))
            ->withExists([
                'paymentRuns as in_active_payment_run' => fn (Builder $query) => $query
                    ->whereIn('state', [Open::$name, Pending::$name])
                    ->where('order_payment_run.is_settled', false),
            ])
            ->lockForUpdate()
            ->get();

        // An order may have been added to another payment run since validation
        if ($orderModels->contains(
            fn (Order $order): bool => $order->in_active_payment_run
                || ! $order->payment_state->canTransitionTo(InOpenPaymentRun::class)
        )) {
            throw ValidationException::withMessages([
                'orders' => ['An order can no longer be added to a payment run.'],
            ])
                ->errorBag('createPaymentRun');
        }

        $payment = app(PaymentRun::class, ['attributes' => $this->data]);
        $payment->save();

        // Remember what was paid when the order entered the run, so a later payment
        // can be told apart from a partial payment made before
        $orders = array_map(
            fn (array $item): array => array_merge($item, [
                'total_paid_at_entry' => $orderModels->find($item['order_id'])->totalPaid(),
            ]),
            $orders
        );

        $payment->orders()->attach($orders);

        $orderModels->each(function (Order $order): void {
            $order->payment_state->transitionTo(InOpenPaymentRun::class);
        });

        return $payment->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $items = $this->getData('orders');
        $orders = resolve_static(Order::class, 'query')
            ->whereKey(array_column($items, 'order_id'))
            ->withExists([
                'paymentRuns as in_active_payment_run' => fn (Builder $query) => $query
                    ->whereIn('state', [Open::$name, Pending::$name])
                    ->where('order_payment_run.is_settled', false),
            ])
            ->get(['id', 'tenant_id', 'currency_id', 'invoice_number', 'balance', 'payment_state'])
            ->keyBy('id');

        $errors = [];
        $seen = [];
        foreach ($items as $index => $item) {
            $order = $orders->get($item['order_id']);

            if (in_array($item['order_id'], $seen)
                || ! $order->invoice_number
                || $order->in_active_payment_run
                || ! $order->payment_state->canTransitionTo(InOpenPaymentRun::class)
            ) {
                $errors['orders.' . $index . '.order_id'] = ['The order cannot be added to a payment run.'];

                continue;
            }

            $seen[] = $item['order_id'];

            $balance = bcround($order->balance ?? 0, 2);

            if (bccomp($item['amount'], 0, 2) !== bccomp($balance, 0, 2)
                || bccomp(bcabs($item['amount']), bcabs($balance), 2) === 1
            ) {
                $errors['orders.' . $index . '.amount'] = ['The amount exceeds the open balance of the order.'];
            }
        }

        // One run is one order to the bank, paid from one account in one currency
        if ($orders->unique('tenant_id')->count() > 1) {
            $errors['orders'][] = 'All orders of a payment run must belong to the same tenant.';
        }

        if ($orders->unique('currency_id')->count() > 1) {
            $errors['orders'][] = 'All orders of a payment run must have the same currency.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)
                ->errorBag('createPaymentRun');
        }
    }
}
