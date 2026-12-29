<?php

namespace FluxErp\Rulesets\PurchaseInvoice;

use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\PurchaseInvoicePosition;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\Numeric;
use FluxErp\Rulesets\ContactBankConnection\BankConnectionRuleset;
use FluxErp\Rulesets\ContactBankConnection\ForeignBankAccountRuleset;
use FluxErp\Rulesets\FluxRuleset;

class UpdatePurchaseInvoiceRuleset extends FluxRuleset
{
    protected static ?string $model = PurchaseInvoice::class;

    public static function getRules(): array
    {
        return array_merge(
            parent::getRules(),
            resolve_static(BankConnectionRuleset::class, 'getRules'),
            resolve_static(ForeignBankAccountRuleset::class, 'getRules'),
            resolve_static(PurchaseInvoicePositionRuleset::class, 'getRules'),
            resolve_static(TagRuleset::class, 'getRules'),
            [
                'purchase_invoice_positions.*.id' => [
                    'integer',
                    app(ModelExists::class, ['model' => PurchaseInvoicePosition::class]),
                ],
            ]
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
                app(ModelExists::class, ['model' => User::class, 'subject' => PurchaseInvoice::class])
                    ->where('is_active', true),
            ],
            'contact_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Contact::class, 'subject' => PurchaseInvoice::class]),
            ],
            'lay_out_user_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => User::class, 'subject' => PurchaseInvoice::class])
                    ->where('is_active', true),
            ],
            'currency_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Currency::class, 'subject' => PurchaseInvoice::class]),
            ],
            'order_type_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => OrderType::class, 'subject' => PurchaseInvoice::class]),
            ],
            'payment_type_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => PaymentType::class, 'subject' => PurchaseInvoice::class]),
            ],
            'tenant_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Tenant::class, 'subject' => PurchaseInvoice::class]),
            ],
            'invoice_date' => 'date',
            'payment_target_date' => 'nullable|date',
            'payment_discount_target_date' => 'nullable|date',
            'payment_discount_percent' => [
                'nullable',
                app(Numeric::class, ['min' => 0, 'max' => 1]),
            ],
            'system_delivery_date' => 'date|nullable|required_with:system_delivery_date_end',
            'system_delivery_date_end' => 'date|nullable|after_or_equal:system_delivery_date',
            'invoice_number' => 'nullable|string|max:255',
            'total_gross_price' => [
                'nullable',
                app(Numeric::class, ['min' => 0]),
            ],
            'is_net' => 'boolean',

            'purchase_invoice_positions' => 'array',
        ];
    }
}
