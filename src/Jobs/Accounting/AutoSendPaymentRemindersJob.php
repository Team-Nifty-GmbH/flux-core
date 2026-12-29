<?php

namespace FluxErp\Jobs\Accounting;

use Cron\CronExpression;
use FluxErp\Actions\PaymentReminder\BundlePaymentReminders;
use FluxErp\Console\Scheduling\Repeatable;
use FluxErp\Enums\RepeatableTypeEnum;
use FluxErp\Events\Order\PaymentReminderNotMailableEvent;
use FluxErp\Models\Order;
use FluxErp\Settings\AccountingSettings;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;

class AutoSendPaymentRemindersJob implements Repeatable, ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public ?array $orderIds = null
    ) {}

    public function __invoke(): void
    {
        $this->handle();
    }

    public static function defaultCron(): ?CronExpression
    {
        return new CronExpression('0 0 * * *');
    }

    public static function description(): ?string
    {
        return 'Automatically send payment reminders for overdue invoices';
    }

    public static function isRepeatable(): bool
    {
        return true;
    }

    public static function name(): string
    {
        return Str::headline(class_basename(static::class));
    }

    public static function parameters(): array
    {
        return [];
    }

    public static function withoutOverlapping(): bool
    {
        return true;
    }

    public static function repeatableType(): RepeatableTypeEnum
    {
        return RepeatableTypeEnum::Invokable;
    }

    public function handle(): void
    {
        if (! app(AccountingSettings::class)->auto_send_reminders) {
            return;
        }

        // Without an email the reminder would be skipped silently, so the users in
        // charge get notified and listeners can deliver it another way.
        resolve_static(Order::class, 'query')
            ->when($this->orderIds, fn (Builder $query) => $query->whereKey($this->orderIds))
            ->wherePaymentReminderDueWithoutMailableAddress()
            ->get()
            ->each(fn (Order $order) => event(
                PaymentReminderNotMailableEvent::make($order)
                    ->subscribeChannel(
                        array_filter([$order->agent_id, $order->responsible_user_id])
                            ?: array_filter([$order->getCreatedBy()])
                    )
            ));

        // No recipient is passed, so every reminder goes to the order's default one.
        $orders = resolve_static(Order::class, 'query')
            ->when($this->orderIds, fn (Builder $query) => $query->whereKey($this->orderIds))
            ->with(['orderType:id,order_type_enum'])
            ->wherePaymentReminderDue()
            ->get(['id', 'order_type_id', 'payment_reminder_current_level'])
            ->filter(fn (Order $order) => ! $order->orderType->order_type_enum->isPurchase()
                && bccomp($order->orderType->order_type_enum->multiplier(), '1') === 0
            )
            ->map(fn (Order $order): array => [
                'id' => $order->getKey(),
                'reminder_level' => (int) $order->payment_reminder_current_level + 1,
            ])
            ->values()
            ->all();

        if (! $orders) {
            return;
        }

        BundlePaymentReminders::make(['orders' => $orders])
            ->validate()
            ->execute();
    }
}
