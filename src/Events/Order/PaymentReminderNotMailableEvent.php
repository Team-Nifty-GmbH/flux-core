<?php

namespace FluxErp\Events\Order;

use FluxErp\Models\Order;
use FluxErp\Support\Event\SubscribableEvent;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched by the automatic payment reminder run for a due invoice whose
 * reminder can not be mailed because no address has an email. Listeners may
 * deliver the reminder another way.
 */
class PaymentReminderNotMailableEvent extends SubscribableEvent
{
    use SerializesModels;

    public function __construct(public Order $order) {}
}
