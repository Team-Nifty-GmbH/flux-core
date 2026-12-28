<?php

namespace FluxErp\View\Printing\Order;

use FluxErp\States\Order\Draft;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;

class Invoice extends OrderView
{
    protected bool $showAlternatives = false;

    public static function isInvoice(): bool
    {
        return true;
    }

    public function render(): View|Factory
    {
        return view('flux::printing.order.invoice', [
            'model' => $this->model,
            'summary' => $this->summary,
        ]);
    }

    public function afterPrinting(): void
    {
        if ($this->preview) {
            return;
        }

        $this->attachToModel();
    }

    public function beforePrinting(): void
    {
        if ($this->preview || $this->model->invoice_number) {
            return;
        }

        DB::transaction(function (): void {
            // Another request may have numbered this order since it was loaded. Take the row from the
            // locking read, a plain read inside the surrounding transaction would return the old snapshot.
            $locked = $this->model->newQuery()
                ->whereKey($this->model->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked?->invoice_number) {
                $this->model->setRawAttributes($locked->getAttributes(), true);

                return;
            }

            $this->model->getSerialNumber('invoice_number');
            $this->model->invoice_date = now();
            $this->model->is_locked = true;

            if ($this->model->state instanceof Draft) {
                $this->model->state->transitionTo('open');
            }

            $this->model->save();
        });
    }

    public function getSubject(): string
    {
        return __('Invoice') . ' ' . ($this->model->invoice_number ?: __('Preview'));
    }
}
