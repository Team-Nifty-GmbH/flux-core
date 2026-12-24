<?php

namespace FluxErp\Rulesets\PurchaseInvoice;

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Models\VatRate;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\Numeric;
use FluxErp\Rulesets\ContactBankConnection\BankConnectionRuleset;
use FluxErp\Rulesets\ContactBankConnection\ForeignBankAccountRuleset;
use FluxErp\Rulesets\FluxRuleset;

class CreateOrderFromPurchaseInvoiceRuleset extends FluxRuleset
{
    public static function getRules(): array
    {
        return array_merge(
            parent::getRules(),
            resolve_static(BankConnectionRuleset::class, 'getRules'),
            resolve_static(ForeignBankAccountRuleset::class, 'getRules'),
            resolve_static(PurchaseInvoicePositionRuleset::class, 'getRules'),
            [
                'purchase_invoice_positions.*.vat_rate_id' => [
                    'required',
                    'integer',
                    app(ModelExists::class, ['model' => VatRate::class])
                        ->where('is_purchase', true),
                ],
            ],
        );
    }

    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => PurchaseInvoice::class]),
            ],
            'approval_user_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => User::class])
                    ->where('is_active', true),
            ],
            'contact_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Contact::class]),
            ],
            'currency_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Currency::class]),
            ],
            'lay_out_user_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => User::class])
                    ->where('is_active', true),
            ],
            'order_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Order::class]),
            ],
            'order_type_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => OrderType::class])
                    ->whereIn(
                        'order_type_enum',
                        array_filter(
                            OrderTypeEnum::cases(),
                            fn (OrderTypeEnum $orderTypeEnum) => $orderTypeEnum->isPurchase()
                        )
                    )
                    ->where('is_active', true),
            ],
            'payment_type_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => PaymentType::class]),
            ],
            'tenant_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Tenant::class]),
            ],
            'invoice_number' => 'required|string|max:255',
            'invoice_date' => 'required|date',
            'payment_target_date' => 'nullable|date',
            'payment_discount_target_date' => 'nullable|date',
            'payment_discount_target' => 'required|integer|min:0',
            'payment_discount_percent' => [
                'required',
                app(Numeric::class, ['min' => 0, 'max' => 1]),
            ],
            'total_gross_price' => [
                'required',
                app(Numeric::class, ['min' => 0]),
            ],
            'is_net' => 'boolean',
        ];
    }
}
