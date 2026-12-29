<?php

namespace FluxErp\Livewire\Forms;

use FluxErp\Actions\Contact\CreateContact;
use FluxErp\Actions\Contact\DeleteContact;
use FluxErp\Actions\Contact\RestoreContact;
use FluxErp\Actions\Contact\UpdateContact;
use FluxErp\Models\Contact;
use FluxErp\Models\Country;
use FluxErp\Models\Language;
use FluxErp\Models\RecordOrigin;
use FluxErp\Models\Tenant;
use FluxErp\Support\Livewire\Attributes\RenderAs;
use FluxErp\Support\Livewire\Attributes\SeparatorAfter;
use FluxErp\Traits\Livewire\Form\SupportsAutoRender;
use Livewire\Attributes\Locked;

class ContactForm extends FluxForm
{
    use SupportsAutoRender;

    public ?int $agent_id = null;

    public ?int $approval_user_id = null;

    public array $categories = [];

    #[RenderAs(
        type: RenderAs::SELECT,
        options: [
            'multiple' => true,
            'select' => 'label:name|value:id',
            ':options' => "resolve_static(\FluxErp\Models\Tenant::class, 'query')->where('is_active', true)->get(['id', 'name'])",
        ],
        label: 'Tenants',
    )]
    public array $tenants = [];

    public ?float $credit_line = null;

    public ?string $creditor_number = null;

    public ?int $currency_id = null;

    public ?string $customer_number = null;

    public ?string $customs_identifier = null;

    public ?string $debtor_number = null;

    public ?int $discount_days = null;

    public ?float $discount_percent = null;

    public ?int $expense_ledger_account_id = null;

    public array $expense_ledger_accounts = [];

    public ?string $footer = null;

    public bool $has_delivery_lock = false;

    public ?string $header = null;

    #[Locked]
    public ?int $id = null;

    public array $industries = [];

    public array $main_address = [];

    #[Locked]
    public ?int $main_address_id = null;

    public ?int $payment_reminder_days_1 = null;

    public ?int $payment_reminder_days_2 = null;

    public ?int $payment_reminder_days_3 = null;

    public ?int $payment_target_days = null;

    public ?int $payment_type_id = null;

    public ?int $price_list_id = null;

    public ?int $purchase_payment_type_id = null;

    public int $rating = 0;

    #[RenderAs(
        type: RenderAs::SELECT,
        options: [
            'select' => 'label:name|value:id',
            'searchable' => true,
            'unfiltered' => true,
            ':request' => "[
                'url' => route('search', \FluxErp\Models\RecordOrigin::class),
                'method' => 'POST',
                'params' => [
                    'searchFields' => ['name'],
                    'where' => [
                        ['model_type', '=', morph_alias(\FluxErp\Models\Contact::class)],
                        ['is_active', '=', true],
                    ],
                ],
            ]",
        ],
        label: 'Contact Origin',
    )]
    public ?int $record_origin_id = null;

    public ?string $vat_id = null;

    public ?int $vat_rate_id = null;

    public ?string $company = null;

    #[RenderAs(
        type: RenderAs::SELECT,
        options: [
            ':options' => "resolve_static(\FluxErp\Enums\SalutationEnum::class, 'valuesLocalized')",
        ],
    )]
    public ?string $salutation = null;

    public ?string $title = null;

    public ?string $firstname = null;

    public ?string $lastname = null;

    public ?string $street = null;

    #[RenderAs(
        type: RenderAs::INPUT,
        label: 'Zip',
        group: 'zip-city',
    )]
    public ?string $zip = null;

    #[RenderAs(
        type: RenderAs::INPUT,
        label: 'City',
        group: 'zip-city',
    )]
    public ?string $city = null;

    #[RenderAs(
        type: RenderAs::SELECT,
        options: [
            'select' => 'label:name|value:id',
            'searchable' => true,
            ':options' => "resolve_static(\FluxErp\Models\Country::class, 'query')->get(['id', 'name'])",
        ],
        label: 'Country',
    )]
    public ?int $country_id = null;

    #[RenderAs(
        type: RenderAs::SELECT,
        options: [
            'select' => 'label:name|value:id',
            'searchable' => true,
            ':options' => "resolve_static(\FluxErp\Models\Language::class, 'query')->get(['id', 'name'])",
        ],
        label: 'Language',
    )]
    #[SeparatorAfter]
    public ?int $language_id = null;

    public ?string $email_primary = null;

    public ?string $phone = null;

    public ?string $phone_mobile = null;

    public function fill($values): void
    {
        if ($values instanceof Contact) {
            $values->loadMissing(['categories:id', 'industries:id', 'tenants:id', 'mainAddress']);

            $values = $values->toArray();
            $values['categories'] = array_column($values['categories'] ?? [], 'id');
            $values['industries'] = array_column($values['industries'] ?? [], 'id');
            $values['expense_ledger_accounts'] = array_column(
                array_map(
                    fn (array $tenant): array => [
                        'tenant_id' => $tenant['id'],
                        'expense_ledger_account_id' => data_get(
                            $tenant,
                            'pivot.expense_ledger_account_id'
                        ),
                    ],
                    $values['tenants'] ?? []
                ),
                'expense_ledger_account_id',
                'tenant_id'
            );
            $values['tenants'] = array_column($values['tenants'] ?? [], 'id');
            $values['main_address'] ??= [];
        }

        parent::fill($values);

        // Convert discount percent from decimal to percent for display
        $this->discount_percent = ! is_null($this->discount_percent)
            ? bcmul($this->discount_percent, 100)
            : null;
    }

    public function reset(...$properties): void
    {
        parent::reset(...$properties);

        $this->language_id = resolve_static(Language::class, 'default')?->getKey();
        $this->country_id = resolve_static(Country::class, 'default')?->getKey();
    }

    public function toActionData(): array
    {
        $data = parent::toActionData();

        $data['expense_ledger_accounts'] = collect($this->expense_ledger_accounts)
            ->only($this->tenants)
            ->map(fn (mixed $ledgerAccountId, int|string $tenantId): array => [
                'tenant_id' => (int) $tenantId,
                'expense_ledger_account_id' => $ledgerAccountId ? (int) $ledgerAccountId : null,
            ])
            ->values()
            ->all();

        // Convert discount percent from percent to decimal for storage
        $data['discount_percent'] = ! is_null($this->discount_percent)
            ? bcdiv($this->discount_percent, 100)
            : null;

        $flatAddressFields = [
            'country_id',
            'language_id',
            'company',
            'title',
            'salutation',
            'firstname',
            'lastname',
            'zip',
            'city',
            'street',
            'email_primary',
            'phone',
            'phone_mobile',
        ];

        foreach ($flatAddressFields as $field) {
            if ($this->{$field} !== null) {
                $data['main_address'][$field] = $this->{$field};
            }

            unset($data[$field]);
        }

        return $data;
    }

    protected function getActions(): array
    {
        return [
            'create' => CreateContact::class,
            'restore' => RestoreContact::class,
            'update' => UpdateContact::class,
            'delete' => DeleteContact::class,
        ];
    }

    protected function renderAsModal(): bool
    {
        return true;
    }

    protected function shouldRenderProperty(string $propertyName): bool
    {
        return match ($propertyName) {
            'country_id' => resolve_static(Country::class, 'query')->count() > 1,
            'language_id' => resolve_static(Language::class, 'query')->count() > 1,
            'record_origin_id' => resolve_static(RecordOrigin::class, 'query')
                ->where('model_type', morph_alias(Contact::class))
                ->where('is_active', true)
                ->exists(),
            'tenants' => resolve_static(Tenant::class, 'query')->where('is_active', true)->count() > 1,
            default => true,
        };
    }
}
