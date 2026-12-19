<?php

namespace FluxErp\Notifications\Order;

use FluxErp\Events\Order\PaymentReminderNotMailableEvent;
use FluxErp\Support\Notification\SubscribableNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;

class PaymentReminderNotMailableNotification extends SubscribableNotification implements ShouldQueue
{
    use Queueable;

    public function subscribe(): array
    {
        return [
            resolve_static(PaymentReminderNotMailableEvent::class, 'class') => 'sendNotification',
        ];
    }

    protected function getDescription(): ?string
    {
        return __('The automatic payment reminder was not sent because the customer has no email address.');
    }

    protected function getModelFromEvent(object $event): ?Model
    {
        return $event->order;
    }

    protected function getNotificationIcon(): ?string
    {
        return 'exclamation-triangle';
    }

    protected function getTitle(): string
    {
        return __(
            'Payment reminder for invoice :invoice_number not sent',
            ['invoice_number' => data_get($this->model, 'invoice_number') ?? ''],
        );
    }
}
