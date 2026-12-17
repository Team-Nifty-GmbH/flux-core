<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Actions\Order\UpdateLockedOrder;
use FluxErp\Actions\PaymentRun\ExportForeignTransferFile;
use FluxErp\Actions\PaymentRun\UpdatePaymentRun;
use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Livewire\Forms\PaymentRunForm;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentRun;
use FluxErp\States\Order\PaymentState\Open;
use FluxErp\States\PaymentRun\Pending;
use FluxErp\States\PaymentRun\Successful;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TeamNiftyGmbH\DataTable\Htmlables\DataTableButton;

class PaymentRunList extends BaseDataTable
{
    public array $accounts = [];

    public array $enabledCols = [
        'bank_connection.iban',
        'state',
        'payment_run_type_enum',
        'total_amount',
    ];

    public ?string $includeBefore = 'flux::livewire.accounting.payment-run.include-before';

    public PaymentRunForm $paymentRunForm;

    protected string $model = PaymentRun::class;

    public function mount(): void
    {
        parent::mount();

        $this->accounts = resolve_static(BankConnection::class, 'query')
            ->get(['id', 'name', 'iban'])
            ->toArray();
    }

    protected function getRowActions(): array
    {
        return [
            DataTableButton::make()
                ->text(__('Edit'))
                ->color('indigo')
                ->wireClick(<<<'JS'
                    edit(record.id);
                JS),
        ];
    }

    public function delete(): bool
    {
        try {
            $this->paymentRunForm->delete();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->paymentRunForm);

            return false;
        }

        $this->loadData();

        return true;
    }

    public function downloadForeignTransferFile(): ?StreamedResponse
    {
        $paymentRun = resolve_static(PaymentRun::class, 'query')
            ->whereKey($this->paymentRunForm->id)
            ->first(['id', 'exported_at']);

        try {
            // Account and execution date go into the file, so unsaved changes count until the first export.
            if (! $paymentRun?->exported_at) {
                $this->paymentRunForm->save();
            }
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->paymentRunForm);

            return null;
        }

        try {
            $xml = ExportForeignTransferFile::make(['id' => $this->paymentRunForm->id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return null;
        }

        if ($paymentRun->exported_at) {
            $this->toast()
                ->warning(__(
                    'Already downloaded on :date. Do not upload it to the bank twice.',
                    ['date' => $paymentRun->exported_at->locale(app()->getLocale())->isoFormat('L LT')]
                ))
                ->send();
        }

        $this->loadPaymentRun($paymentRun->fresh());
        $this->loadData();

        return response()->streamDownload(
            fn () => print ($xml),
            'payment-run-' . $paymentRun->getKey() . '.xml',
            ['Content-Type' => 'application/xml']
        );
    }

    #[Renderless]
    public function edit(PaymentRun $paymentRun): void
    {
        $this->loadPaymentRun($paymentRun);

        $this->js(<<<'JS'
            $tsui.open.modal('execute-payment-run');
        JS);
    }

    public function executePaymentRun(): bool
    {
        try {
            $this->paymentRunForm->save();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->paymentRunForm);

            return false;
        }

        $this->loadData();

        return true;
    }

    public function markForeignTransferExecuted(): bool
    {
        $paymentRun = resolve_static(PaymentRun::class, 'query')
            ->whereKey($this->paymentRunForm->id)
            ->first();

        if (
            ! $paymentRun?->state instanceof Pending
            || $paymentRun->payment_run_type_enum !== PaymentRunTypeEnum::ForeignTransfer
        ) {
            $this->toast()
                ->error(__('Only a foreign transfer run waiting for the bank can be marked as executed.'))
                ->send();

            return false;
        }

        try {
            UpdatePaymentRun::make([
                'id' => $paymentRun->getKey(),
                'state' => Successful::$name,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->loadData();

        return true;
    }

    public function removeOrder(int $id): bool
    {
        $paymentRunId = $this->paymentRunForm->id;

        $paymentRun = resolve_static(PaymentRun::class, 'query')
            ->whereKey($paymentRunId)
            ->first();

        if ($paymentRun->exported_at) {
            $this->toast()
                ->error(__('The file was already downloaded, orders can no longer be removed.'))
                ->send();

            return false;
        }

        $order = resolve_static(Order::class, 'query')
            ->select(['id', 'payment_state'])
            ->whereKey($id)
            ->first();

        $paymentRun->orders()->detach($id);

        if ($order?->payment_state->canTransitionTo(Open::class)) {
            try {
                UpdateLockedOrder::make([
                    'id' => $order->getKey(),
                    'payment_state' => Open::$name,
                ])
                    ->validate()
                    ->execute();
            } catch (ValidationException|UnauthorizedException $e) {
                exception_to_notifications($e, $this);
            }
        }

        $paymentRun = resolve_static(PaymentRun::class, 'query')
            ->whereKey($paymentRunId)
            ->first();

        if ($paymentRun->orders()->doesntExist()) {
            $this->delete();

            return true;
        }

        $this->loadPaymentRun($paymentRun);

        return false;
    }

    protected function loadPaymentRun(PaymentRun $paymentRun): void
    {
        $paymentRun
            ->load([
                'orders' => fn (BelongsToMany $query) => $query
                    ->select([
                        'orders.id',
                        'orders.invoice_number',
                        'orders.contact_bank_connection_id',
                        'orders.address_invoice_id',
                        'orders.iban',
                        'orders.bic',
                        'orders.account_number',
                        'orders.bank_code',
                        'orders.bank_country_id',
                        'orders.account_holder',
                        'orders.bank_name',
                    ])
                    ->with([
                        'bankCountry:id,iso_alpha2',
                        'contactBankConnection:id,iban,bic,account_number,bank_code,bank_country_id,account_holder,bank_name',
                        'contactBankConnection.bankCountry:id,iso_alpha2',
                        'addressInvoice:id,name',
                    ])
                    ->withPivot('amount'),
            ]);

        $this->paymentRunForm->fill($paymentRun);
        $this->paymentRunForm->orders = $paymentRun->orders
            ->map(fn (Order $order) => array_merge(
                $order->toArray(),
                [
                    'bank_details' => $order->payeeBankDetails(),
                    'awv_hint' => PaymentRun::exceedsAwvThreshold($order->pivot->amount),
                ]
            ))
            ->toArray();
    }
}
