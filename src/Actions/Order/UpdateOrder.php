<?php

namespace FluxErp\Actions\Order;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\AddressType;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Rulesets\Order\UpdateOrderRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UpdateOrder extends FluxAction
{
    public static function models(): array
    {
        return [Order::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateOrderRuleset::class;
    }

    public function performAction(): Model
    {
        $addresses = Arr::pull($this->data, 'addresses');
        $users = Arr::pull($this->data, 'users');

        $order = resolve_static(Order::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();
        if ($this->getData('address_delivery')) {
            // Custom address_delivery provided - use its id if present, otherwise null (custom address)
            $this->data['address_delivery_id'] = $this->getData('address_delivery.id');
        }

        $approvalUserId = $this->getData('approval_user_id', $order->approval_user_id);
        if ($approvalUserId !== $order->approval_user_id) {
            $order->approvalUser?->unsubscribeNotificationChannel($order->broadcastChannel());
        }

        $order->fill($this->data);

        if ($order->isDirty('contact_id')
            && ! $order->isDirty('address_invoice_id')
            && resolve_static(ContactBankConnection::class, 'query')
                ->whereKey($order->contact_bank_connection_id)
                ->where('contact_id', $order->contact_id)
                ->doesntExist()
        ) {
            $order->fill(
                array_fill_keys(
                    array_diff(
                        ['contact_bank_connection_id', 'iban', 'account_holder', 'bank_name', 'bic'],
                        array_keys($order->getDirty())
                    ),
                    null
                )
            );
        }

        $order->save();

        if (! is_null($addresses)) {
            $addresses = collect($addresses)
                ->unique(fn (array $address) => data_get($address, 'address_id')
                    . '_'
                    . data_get($address, 'address_type_id')
                )
                ->keyBy('address_id')
                ->toArray();

            $order->addresses()->sync($addresses);
        }

        if (! is_null($users)) {
            $order->users()->sync($users);
        }

        return $order->withoutRelations()->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $order = resolve_static(Order::class, 'query')
            ->whereKey($this->data['id'])
            ->first();

        if ($order->is_locked) {
            throw ValidationException::withMessages([
                'is_locked' => ['Order is locked'],
            ])
                ->errorBag('updateOrder');
        }

        $errors = [];
        $hasTenants = [
            'address_invoice_id' => Address::class,
            'address_delivery_id' => Address::class,
            'order_type_id' => OrderType::class,
            'payment_type_id' => PaymentType::class,
            'address_delivery.id' => Address::class,
            'addresses.*.address_id' => Address::class,
            'addresses.*.address_type_id' => AddressType::class,
        ];
        $tenantId = $order->tenant_id;
        foreach ($hasTenants as $key => $class) {
            $values = $this->getData($key);
            if (! $values) {
                continue;
            }

            $values = Arr::wrap($values);
            foreach ($values as $index => $value) {
                if (resolve_static($class, 'query')
                    ->whereKey($value)
                    ->whereHasTenant($tenantId)
                    ->doesntExist()
                ) {
                    $errors += [
                        str_replace('*', $index, $key) => [
                            Str::headline(morph_alias($class)) . ' not found on given tenant.',
                        ],
                    ];
                }
            }
        }

        $contactId = (int) ($this->getData('contact_id') ?? $order->contact_id);
        $isContactChanged = $contactId !== (int) $order->contact_id;
        if ($isContactChanged) {
            if (resolve_static(Contact::class, 'query')
                ->whereKey($contactId)
                ->whereHasTenant($tenantId)
                ->doesntExist()
            ) {
                $errors += [
                    'contact_id' => ['Contact not found on given tenant.'],
                ];
            }

            if (resolve_static(Address::class, 'query')
                ->whereKey($this->getData('address_invoice_id') ?? $order->address_invoice_id)
                ->where('contact_id', $contactId)
                ->doesntExist()
            ) {
                $errors += [
                    'contact_id' => ['The invoice address does not belong to this contact.'],
                ];
            }
        }

        $updatedOrderType = false;
        if ($this->data['order_type_id'] ?? false) {
            $updatedOrderType = $order->order_type_id !== $this->data['order_type_id'] ?
                $this->data['order_type_id'] : false;
        }

        if (($this->data['invoice_number'] ?? false)
            || (($updatedOrderType || $isContactChanged) && ! is_null($order->invoice_number))
        ) {
            $isPurchase = resolve_static(OrderType::class, 'query')
                ->whereKey($updatedOrderType ?: $order->order_type_id)
                ->whereIn('order_type_enum', [OrderTypeEnum::Purchase->value, OrderTypeEnum::PurchaseRefund->value])
                ->exists();

            if (resolve_static(Order::class, 'query')
                ->where('id', '!=', $this->data['id'])
                ->where('tenant_id', $order->tenant_id)
                ->where('invoice_number', $this->data['invoice_number'] ?? $order->invoice_number)
                ->when($isPurchase, fn (Builder $query) => $query->where('contact_id', $contactId))
                ->exists()
            ) {
                $errors += [
                    'invoice_number' => ['Invoice number already exists'],
                ];
            }
        }

        if (
            ! is_null($this->getData('contract_total_amount'))
            && ! resolve_static(OrderType::class, 'query')
                ->whereKey($updatedOrderType ?: $order->order_type_id)
                ->value('order_type_enum')
                ?->isSubscription()
        ) {
            $errors += [
                'contract_total_amount' => ['Only subscription orders can carry a contract total amount.'],
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag('updateOrder');
        }
    }
}
