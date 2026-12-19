<?php

namespace FluxErp\View\Printing\Order;

use FluxErp\Contracts\SignablePrintView;

class OrderConfirmation extends OrderView implements SignablePrintView
{
    protected bool $printsTermsAndConditions = true;

    public function getSubject(): string
    {
        return __('Order Confirmation') . ' ' . ($this->model->order_number ?: __('Preview'));
    }
}
