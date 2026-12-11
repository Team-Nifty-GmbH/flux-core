<?php

namespace FluxErp\Rulesets\Order;

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\Lead;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Models\VatRate;
use FluxErp\Rules\ExistsWithForeign;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\Numeric;
use FluxErp\Rules\ValidStateRule;
use FluxErp\Rulesets\Address\PostalAddressRuleset;
use FluxErp\Rulesets\ContactBankConnection\BankConnectionRuleset;
use FluxErp\Rulesets\ContactBankConnection\ForeignBankAccountRuleset;
use FluxErp\Rulesets\FluxRuleset;
use FluxErp\States\Order\DeliveryState\DeliveryState;
use FluxErp\States\Order\PaymentState\PaymentState;
use Illuminate\Support\Arr;

class CreateOrderRuleset extends FluxRuleset
{
    protected static ?string $model = Order::class;

    public static function getRules(): array
    {
        return array_merge(
            parent::getRules(),
            resolve_static(BankConnectionRuleset::class, 'getRules'),
            resolve_static(ForeignBankAccountRuleset::class, 'getRules'),
            Arr::prependKeysWith(
                resolve_static(PostalAddressRuleset::class, 'getRules'),
                'address_invoice.'
            ),
            Arr::prependKeysWith(
                resolve_static(PostalAddressRuleset::class, 'getRules'),
                'address_delivery.'
            ),
            resolve_static(AddressRuleset::class, 'getRules'),
            resolve_static(UserRuleset::class, 'getRules')
        );
    }

    public function rules(): array
    {
        return [
            'uuid' => 'nullable|string|uuid|unique:orders,uuid',
            'approval_user_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => User::class]),
            ],
            'parent_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Order::class]),
            ],
            'created_from_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Order::class]),
            ],
            'tenant_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Tenant::class]),
            ],
            'agent_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => User::class]),
            ],
            'contact_id' => [
                'required_without:address_invoice_id',
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Contact::class]),
            ],
            'contact_bank_connection_id' => [
                'integer',
                'nullable',
                app(ExistsWithForeign::class, [
                    'foreignAttribute' => 'contact_id',
                    'table' => 'contact_bank_connections',
                ]),
            ],
            'currency_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Currency::class]),
            ],
            'address_invoice_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Address::class]),
            ],
            'address_delivery_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Address::class]),
            ],
            'language_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Language::class]),
            ],
            'order_type_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => OrderType::class]),
            ],
            'price_list_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => PriceList::class]),
            ],
            'unit_price_price_list_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => PriceList::class]),
            ],
            'payment_type_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => PaymentType::class]),
            ],
            'responsible_user_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => User::class]),
            ],
            'vat_rate_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => VatRate::class])
                    ->where('is_tax_exemption', true),
            ],
            'lead_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Lead::class]),
            ],

            'address_invoice' => [
                'array',
                'nullable',
            ],
            'address_delivery' => [
                'array',
                'nullable',
            ],
            'address_delivery.id' => [
                'nullable',
                'integer',
            ],

            'delivery_state' => [
                'string',
                ValidStateRule::make(DeliveryState::class),
            ],
            'payment_state' => [
                'string',
                ValidStateRule::make(PaymentState::class),
            ],

            'payment_target' => [
                'required_with:payment_discount_target',
                'required_without_all:address_invoice_id,contact_id',
                'integer',
                'min:0',
            ],
            'payment_discount_target' => 'integer|min:0|nullable|lte:payment_target',
            'payment_discount_percent' => [
                'nullable',
                app(Numeric::class, ['min' => 0, 'max' => 1]),
            ],
            'header_discount' => 'numeric|min:0|nullable',
            'margin' => 'numeric|nullable',
            'contract_total_amount' => [
                'nullable',
                app(Numeric::class),
            ],
            'payment_reminder_days_1' => 'integer|nullable|min:1',
            'payment_reminder_days_2' => 'integer|nullable|min:1',
            'payment_reminder_days_3' => 'integer|nullable|min:1',
            'payment_reminder_current_level' => 'integer|nullable|min:0',
            'payment_reminder_next_date' => 'date|nullable',

            'order_number' => 'sometimes|required|string|max:255|unique:orders',
            'commission' => 'string|max:255|nullable',
            'host_name' => 'string|max:255|nullable',
            'payment_purpose_pattern' => 'nullable|string|max:255',
            'header' => 'string|nullable',
            'footer' => 'string|nullable',
            'logistic_note' => 'string|nullable',
            'tracking_email' => 'email|max:255|nullable',
            'payment_texts' => 'array|nullable',

            'order_date' => 'date',
            'invoice_date' => 'date|nullable',
            'invoice_number' => 'string|max:255',
            'system_delivery_date' => 'date|nullable|required_with:system_delivery_date_end',
            'system_delivery_date_end' => 'date|nullable|after_or_equal:system_delivery_date',
            'customer_delivery_date' => 'date|nullable',
            'date_of_approval' => 'date|nullable',

            'has_logistic_notify_phone_number' => 'boolean',
            'has_logistic_notify_number' => 'boolean',
            'is_locked' => 'boolean',
            'is_self_billed' => 'boolean',
            'is_new_customer' => 'boolean',
            'is_imported' => 'boolean',
            'is_merge_invoice' => 'boolean',
            'is_confirmed' => 'boolean',
            'is_paid' => 'boolean',
            'requires_approval' => 'boolean',
        ];
    }
}
