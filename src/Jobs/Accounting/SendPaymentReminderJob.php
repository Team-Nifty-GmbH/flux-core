<?php

namespace FluxErp\Jobs\Accounting;

use FluxErp\Actions\MailMessage\SendMail;
use FluxErp\Actions\PaymentReminder\CreatePaymentReminder;
use FluxErp\Actions\PaymentReminder\MarkPaymentReminderSent;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentReminder;
use FluxErp\Models\PaymentReminderText;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class SendPaymentReminderJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $orderId,
        public ?string $recipientOverride = null,
        public ?int $reminderLevel = null,
    ) {}

    public function handle(): void
    {
        $lock = Cache::lock('payment-reminder-' . $this->orderId, 600);

        if (! $lock->get()) {
            $this->failSending(
                resolve_static(Order::class, 'query')
                    ->whereKey($this->orderId)
                    ->value('invoice_number'),
                __('Another reminder for this invoice is already being sent.')
            );

            return;
        }

        try {
            $this->send();
        } finally {
            $lock->release();
        }
    }

    protected function abort(PaymentReminder $reminder, Order $order, ?string $reason, ?array $to = null): void
    {
        $this->cleanup(
            $reminder,
            $order,
            'payment_reminder_send_failed',
            'Payment reminder send failed',
            $reason,
            $to,
        );

        // Fail the batch job so the finished-batch toast reports the delivery
        // failure instead of telling the user every reminder went out.
        $this->failSending($order->invoice_number, $reason);
    }

    protected function cleanup(
        PaymentReminder $reminder,
        Order $order,
        string $event,
        string $message,
        ?string $reason,
        ?array $to = null
    ): void {
        PaymentReminder::withoutEvents(fn () => $reminder->forceDelete());

        activity()
            ->event($event)
            ->byAnonymous()
            ->performedOn($order)
            ->withProperties(array_filter([
                'error' => $reason,
                'to' => $to,
            ]))
            ->log($message);
    }

    protected function failSending(?string $invoiceNumber, ?string $reason): void
    {
        $this->fail(new RuntimeException(
            __('Payment reminder for invoice :invoice_number could not be sent: :reason', [
                'invoice_number' => $invoiceNumber,
                'reason' => $reason ?? __('Unknown error'),
            ])
        ));
    }

    protected function send(): void
    {
        $order = resolve_static(Order::class, 'query')
            ->whereKey($this->orderId)
            ->with(['contact'])
            ->wherePaymentReminderEligible()
            ->first();

        if (! $order) {
            return;
        }

        $expectedLevel = $this->reminderLevel ?? null;

        if (! is_null($expectedLevel) && ! $order->isPaymentReminderDue($expectedLevel)) {
            $this->failSending($order->invoice_number, __('The reminder is no longer due at this level.'));

            return;
        }

        $reminder = CreatePaymentReminder::make([
            'order_id' => $order->getKey(),
            'reminder_level' => (int) $order->payment_reminder_current_level + 1,
            'mark_as_sent' => false,
        ])
            ->validate()
            ->execute();

        // Only send when a reminder text exists for exactly this level; otherwise
        // keep the invoice in the run but do not send anything.
        $text = resolve_static(PaymentReminderText::class, 'query')
            ->where('reminder_level', $reminder->reminder_level)
            ->first();

        if (! $text) {
            $this->skip($reminder, $order, 'No payment reminder text for level ' . $reminder->reminder_level);

            return;
        }

        if (! $text->emailTemplate) {
            $this->skip($reminder, $order, 'Missing payment reminder template');

            return;
        }

        $attachments = [
            [
                'model_type' => $reminder->getMorphClass(),
                'model_id' => $reminder->getKey(),
                'view' => 'payment-reminder',
                'attach_relation' => 'order',
            ],
        ];

        if ($invoicePdf = $reminder->order->invoice()) {
            $attachments[] = [
                'id' => $invoicePdf->getKey(),
                'name' => $invoicePdf->file_name,
            ];
        }

        $address = $order->resolveMailablePaymentReminderAddress();

        $to = $text->mail_to ?? [];
        if ($email = $this->recipientOverride ?: $address?->email_primary) {
            $to[] = $email;
        }

        $to = array_values(array_unique(array_filter($to)));
        $cc = array_values(array_unique(array_filter($text->mail_cc ?? [])));

        if (! $to) {
            $this->abort($reminder, $order, 'No recipient address');

            return;
        }

        $result = SendMail::make([
            'template_id' => $text->email_template_id,
            'to' => $to,
            'cc' => $cc ?: null,
            'attachments' => $attachments,
            'blade_parameters' => [
                'order' => $order,
                'contact' => $order->contact,
                'paymentReminder' => $reminder,
                'paymentReminders' => collect([$reminder]),
                'orders' => collect([$order]),
            ],
            'communicatables' => [
                [
                    'communicatable_type' => $order->getMorphClass(),
                    'communicatable_id' => $order->getKey(),
                ],
            ],
        ])
            ->force()
            ->validate()
            ->execute();

        if (! data_get($result, 'success', false)) {
            $this->abort(
                $reminder,
                $order,
                data_get($result, 'error') ?? data_get($result, 'message'),
                $to,
            );

            return;
        }

        MarkPaymentReminderSent::make(['id' => $reminder->getKey()])
            ->validate()
            ->execute();
    }

    protected function skip(PaymentReminder $reminder, Order $order, ?string $reason): void
    {
        $this->cleanup(
            $reminder,
            $order,
            'payment_reminder_skipped',
            'Payment reminder skipped',
            $reason,
        );
    }
}
