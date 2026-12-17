<?php

namespace FluxErp\Livewire\Order;

use FluxErp\Actions\Order\ResetPaymentReminderLevel;
use FluxErp\Actions\OrderTransaction\CreateOrderTransaction;
use FluxErp\Actions\Transaction\CreateTransaction;
use FluxErp\Livewire\DataTables\OrderTransactionList;
use FluxErp\Livewire\Forms\OrderForm;
use FluxErp\Livewire\Forms\OrderTransactionForm;
use FluxErp\Livewire\Forms\TransactionForm;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Transaction;
use FluxErp\Support\Livewire\Attributes\DataTableForm;
use FluxErp\Traits\Livewire\DataTable\DataTableHasFormEdit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Modelable;
use Livewire\Attributes\Renderless;
use Spatie\Permission\Exceptions\UnauthorizedException;
use TeamNiftyGmbH\DataTable\Htmlables\DataTableButton;

class Accounting extends OrderTransactionList
{
    use DataTableHasFormEdit;

    public array $enabledCols = [
        'amount',
        'transaction.purpose',
        'transaction.value_date',
    ];

    public array $formatters = [
        'amount' => ['coloredMoney', ['property' => 'currency_iso']],
    ];

    public ?string $modelKeyName = 'pivot_id';

    #[Modelable]
    public OrderForm $order;

    #[DataTableForm(modalName: 'order-transaction-modal')]
    public OrderTransactionForm $orderTransactionForm;

    public TransactionForm $transactionForm;

    public ?int $newPaymentReminderLevel = null;

    protected ?string $includeBefore = 'flux::livewire.order.accounting';

    protected function getTableActions(): array
    {
        return [
            DataTableButton::make()
                ->text(__('Add'))
                ->color('indigo')
                ->wireClick('editTransaction()')
                ->when(fn () => resolve_static(CreateTransaction::class, 'canPerformAction', [false])),
        ];
    }

    #[Renderless]
    public function calcExchangeRate(): void
    {
        $this->orderTransactionForm->calcExchangeRate();
    }

    #[Renderless]
    public function calcOrderCurrencyAmount(): void
    {
        $this->orderTransactionForm->calcOrderCurrencyAmount();
    }

    #[Renderless]
    public function editTransaction(?Transaction $transaction): void
    {
        $this->transactionForm->reset();
        $this->transactionForm->fill($transaction);
        if (! $this->transactionForm->booking_date) {
            $this->transactionForm->booking_date = now()->format('Y-m-d');
        }

        if (! $this->transactionForm->value_date) {
            $this->transactionForm->value_date = now()->format('Y-m-d');
        }
        $this->transactionForm->order_id = $this->order->id;

        $this->js(<<<'JS'
            $tsui.open.modal('transaction-details-modal');
        JS);

        if (! $transaction) {
            $this->transactionForm->amount = $this->order->balance;
        }
    }

    #[Renderless]
    public function previewPaymentPurposePattern(?string $pattern): array
    {
        if (blank($pattern)) {
            return [];
        }

        // The matching job does a plain case-insensitive substring check, so the
        // preview must treat LIKE wildcards in the input as literal characters.
        $escaped = addcslashes(strtolower($pattern), '%_\\');

        return resolve_static(Transaction::class, 'query')
            ->whereRaw('LOWER(purpose) LIKE ?', ['%' . $escaped . '%'])
            ->with('currency:id,iso')
            ->latest('booking_date')
            ->limit(5)
            ->get(['id', 'currency_id', 'booking_date', 'amount', 'purpose', 'counterpart_name'])
            ->map(fn (Transaction $transaction): array => [
                'booking_date' => $transaction->booking_date?->isoFormat('L'),
                'amount' => Number::currency(
                    (float) $transaction->amount,
                    $transaction->currency?->iso ?? '',
                    app()->getLocale()
                ),
                'counterpart_name' => $transaction->counterpart_name,
                'purpose' => Str::limit((string) $transaction->purpose, 100),
            ])
            ->all();
    }

    #[Renderless]
    public function resetPaymentReminderLevel(): bool
    {
        try {
            $result = ResetPaymentReminderLevel::make([
                'id' => $this->order->id,
                'payment_reminder_current_level' => $this->newPaymentReminderLevel,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->order);

            return false;
        }

        $this->order->payment_reminder_current_level = $result->payment_reminder_current_level;
        $this->reset('newPaymentReminderLevel');

        $this->toast()
            ->success(__('Payment Reminder Level set successfully'))
            ->send();

        return true;
    }

    #[Renderless]
    public function saveTransaction(): bool
    {
        $transactionId = $this->transactionForm->id;
        $form = $this->transactionForm;

        try {
            DB::transaction(function () use (&$form): void {
                $this->transactionForm->save();

                $form = $this->orderTransactionForm;
                CreateOrderTransaction::make([
                    'order_id' => $this->order->id,
                    'transaction_id' => $this->transactionForm->id,
                    'amount' => $this->transactionForm->amount,
                    'is_accepted' => true,
                ])
                    ->checkPermission()
                    ->validate()
                    ->execute();
            });
        } catch (ValidationException|UnauthorizedException $e) {
            $this->transactionForm->id = $transactionId;
            exception_to_notifications($e, $this, form: $form);

            return false;
        }

        $this->loadData();

        return true;
    }

    protected function getBuilder(Builder $builder): Builder
    {
        return $builder->where('order_id', $this->order->id)
            ->with([
                'transaction',
                'transaction.currency:id,iso,symbol',
            ]);
    }

    protected function getReturnKeys(): array
    {
        return array_merge(
            parent::getReturnKeys(),
            [
                'currency_iso',
            ]
        );
    }

    protected function getTableActionsDataTableHasFormEdit(): array
    {
        return [];
    }

    protected function getViewData(): array
    {
        return array_merge(
            parent::getViewData(),
            [
                'bankConnections' => resolve_static(BankConnection::class, 'query')
                    ->get(['bank_connections.id', 'name', 'iban']),
            ]
        );
    }

    protected function augmentItemArray(array &$itemArray, Model $item): void
    {
        $itemArray['currency_iso'] = $item->transaction?->currency?->iso;
    }
}
