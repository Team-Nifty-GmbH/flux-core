<?php

namespace FluxErp\Livewire\Widgets;

use Carbon\Carbon;
use Closure;
use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\DataTables\OrderPositionList;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Traits\Livewire\Widget\HasTrendExpressions;
use FluxErp\Traits\Livewire\Widget\IsTimeFrameAwareWidget;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TeamNiftyGmbH\DataTable\Exports\DataTableExport;
use TeamNiftyGmbH\DataTable\Helpers\SessionFilter;

class NetAmountByLedgerAccountAndMonth extends Component
{
    use HasTrendExpressions, IsTimeFrameAwareWidget;

    public string $direction = 'sales';

    #[Locked]
    public array $months = [];

    #[Locked]
    public array $rows = [];

    #[Locked]
    public string $total = '0.00';

    #[Locked]
    public array $totals = [];

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public static function getCategory(): ?string
    {
        return 'Finance';
    }

    public static function getDefaultHeight(): int
    {
        return 2;
    }

    public static function getDefaultWidth(): int
    {
        return 4;
    }

    public function mount(): void
    {
        $this->calculateByTimeFrame();
    }

    public function render(): View
    {
        return view('flux::livewire.widgets.net-amount-by-ledger-account-and-month');
    }

    #[Renderless]
    public function calculateByTimeFrame(): void
    {
        $this->months = [];
        $this->rows = [];
        $this->total = '0.00';
        $this->totals = [];

        foreach ($this->query()->get() as $row) {
            $id = $row->ledger_account_id;
            $amount = bcadd((string) ($row->total_net ?? 0), '0', 2);

            $this->rows[$id] ??= [
                'id' => $id,
                'label' => is_null($id)
                    ? __('Not Assigned')
                    : trim($row->ledger_account_number . ' ' . $row->ledger_account_name),
                'months' => [],
                'total' => '0.00',
            ];
            $this->rows[$id]['months'][$row->month] = $amount;
            $this->rows[$id]['total'] = bcadd($this->rows[$id]['total'], $amount, 2);
            $this->totals[$row->month] = bcadd(
                data_get($this->totals, $row->month, '0'),
                $amount,
                2
            );
            $this->total = bcadd($this->total, $amount, 2);
        }

        ksort($this->totals);
        $this->rows = array_values($this->rows);
        $this->months = array_keys($this->totals);
    }

    #[Renderless]
    public function export(): StreamedResponse
    {
        return (new DataTableExport(
            $this->query(),
            ['ledger_account_number', 'ledger_account_name', 'month', 'total_net']
        ))
            ->download(
                'net-amount-by-ledger-account-and-month_'
                    . now()->toDateTimeLocalString('minute')
                    . '.xlsx'
            );
    }

    #[Renderless]
    public function show(?int $ledgerAccountId, string $month): void
    {
        if (! in_array($month, $this->months, true)) {
            return;
        }

        $monthStart = Carbon::createFromFormat('!Y-m', $month);
        $start = max($this->getStart()->toDateString(), $monthStart->toDateString());
        $end = min($this->getEnd()->toDateString(), $monthStart->endOfMonth()->toDateString());
        $orderConstraint = $this->orderConstraint($start, $end);

        SessionFilter::make(
            Livewire::new(resolve_static(OrderPositionList::class, 'class'))->getCacheKey(),
            fn (Builder $query) => $query
                ->where('is_alternative', false)
                ->where('ledger_account_id', $ledgerAccountId)
                ->whereHas('order', $orderConstraint),
            __($this->isPurchase() ? 'Purchase' : 'Sales') . ' '
            . static::getLabel() . ' '
            . __('between :start and :end', ['start' => $start, 'end' => $end]),
        )
            ->store();

        $this->redirectRoute('orders.order-positions', navigate: true);
    }

    public function updatedDirection(): void
    {
        if (! in_array($this->direction, ['sales', 'purchase'], true)) {
            $this->direction = 'sales';
        }

        $this->calculateByTimeFrame();
    }

    protected function isPurchase(): bool
    {
        return $this->direction === 'purchase';
    }

    protected function liveUpdates(): array
    {
        return [
            $this->modelChannel(Order::class) => [
                Order::class => ['locked'],
            ],
        ];
    }

    /**
     * Shared by the aggregate and the drill down, so a cell and its position list always match.
     */
    protected function orderConstraint(string $start, string $end): Closure
    {
        $isPurchase = $this->isPurchase();

        return fn (Builder $query) => $query
            ->whereNotNull('invoice_number')
            ->whereBetween('invoice_date', [$start, $end])
            ->when(
                $isPurchase,
                fn (Builder $query) => $query->purchase(),
                fn (Builder $query) => $query->revenue()
            );
    }

    protected function query(): Builder
    {
        $query = resolve_static(OrderPosition::class, 'query');
        $month = $this->getTrendExpression(
            $query->getConnection()->getDriverName(),
            'orders.invoice_date',
            'month'
        );

        // Positions are stored signed: refunds and retoures are negative on sales, purchases
        // negative and purchase refunds positive. Flipping the purchase side shows expenses as
        // positive amounts.
        $sign = $this->isPurchase() ? -1 : 1;

        return $query
            ->join('orders', 'orders.id', '=', 'order_positions.order_id')
            ->leftJoin(
                'ledger_accounts',
                'ledger_accounts.id',
                '=',
                'order_positions.ledger_account_id'
            )
            ->where('order_positions.is_alternative', false)
            ->whereHas(
                'order',
                $this->orderConstraint(
                    $this->getStart()->toDateString(),
                    $this->getEnd()->toDateString()
                )
            )
            ->select([
                'order_positions.ledger_account_id',
                'ledger_accounts.number as ledger_account_number',
                'ledger_accounts.name as ledger_account_name',
            ])
            ->selectRaw($month . ' as month')
            ->selectRaw(
                'ROUND(SUM(order_positions.total_net_price) * ' . $sign . ', 2) as total_net'
            )
            ->groupBy(
                'order_positions.ledger_account_id',
                'ledger_accounts.number',
                'ledger_accounts.name',
                'month'
            )
            ->orderBy('ledger_accounts.number')
            ->orderBy('order_positions.ledger_account_id')
            ->orderBy('month');
    }
}
