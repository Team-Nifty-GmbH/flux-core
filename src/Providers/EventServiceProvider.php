<?php

namespace FluxErp\Providers;

use Carbon\Translator;
use FluxErp\Listeners\Auth\LoginListener;
use FluxErp\Listeners\Auth\LogoutListener;
use FluxErp\Listeners\Auth\RevokeShareTargetToken;
use FluxErp\Listeners\BroadcastEventSubscriber;
use FluxErp\Listeners\CacheKeyWrittenListener;
use FluxErp\Listeners\MailMessage\CreateMailExecutedSubscriber;
use FluxErp\Listeners\MessageSendingEventSubscriber;
use FluxErp\Listeners\Notifications\EloquentEventSubscriber;
use FluxErp\Listeners\Order\OfferSignedSubscriber;
use FluxErp\Listeners\Order\OrderInvoiceAddedSubscriber;
use FluxErp\Listeners\Order\OrderStockSubscriber;
use FluxErp\Listeners\Product\DispatchVariantInheritanceMigration;
use FluxErp\Listeners\RegisterMobilePushToken;
use FluxErp\Listeners\SnapshotEventSubscriber;
use FluxErp\Listeners\StoreSignedDocumentSubscriber;
use FluxErp\Listeners\Ticket\CommentCreatedListener;
use FluxErp\Models\Comment;
use FluxErp\Models\Schedule;
use FluxErp\Notifications\Comment\CommentCreatedNotification;
use FluxErp\Notifications\Order\DocumentSignedNotification;
use FluxErp\Notifications\Order\OrderApprovalRequestNotification;
use FluxErp\Notifications\Order\PaymentReminderNotMailableNotification;
use FluxErp\Notifications\Order\SubscriptionOrderFailedNotification;
use FluxErp\Notifications\Task\TaskAssignedNotification;
use FluxErp\Notifications\Task\TaskCreatedNotification;
use FluxErp\Notifications\Task\TaskReminderNotification;
use FluxErp\Notifications\Task\TaskUpdatedNotification;
use FluxErp\Notifications\Ticket\TicketAssignedNotification;
use FluxErp\Notifications\Ticket\TicketCreatedNotification;
use FluxErp\Notifications\Ticket\TicketUpdatedNotification;
use FluxErp\Support\Database\TableColumnCache;
use FluxErp\Support\QueueMonitor\QueueMonitorManager;
use FluxErp\Traits\Job\TracksSchedule;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Spatie\LaravelSettings\Events\SavingSettings;
use TallStackUi\Components\Form\Date\Component as Date;
use TallStackUi\Components\Form\Time\Component as Time;
use Throwable;

class EventServiceProvider extends ServiceProvider
{
    protected $listen = [
        Login::class => [
            LoginListener::class,
            RegisterMobilePushToken::class,
        ],
        Logout::class => [
            LogoutListener::class,
            RevokeShareTargetToken::class,
        ],
        KeyWritten::class => [
            CacheKeyWrittenListener::class,
        ],
        SavingSettings::class => [
            DispatchVariantInheritanceMigration::class,
        ],
    ];

    protected $subscribe = [
        BroadcastEventSubscriber::class,
        EloquentEventSubscriber::class,
        SnapshotEventSubscriber::class,
        OrderStockSubscriber::class,
        OrderInvoiceAddedSubscriber::class,
        OfferSignedSubscriber::class,
        StoreSignedDocumentSubscriber::class,
        MessageSendingEventSubscriber::class,
        CreateMailExecutedSubscriber::class,
        CommentCreatedNotification::class,
        DocumentSignedNotification::class,
        OrderApprovalRequestNotification::class,
        PaymentReminderNotMailableNotification::class,
        SubscriptionOrderFailedNotification::class,
        TaskAssignedNotification::class,
        TaskCreatedNotification::class,
        TaskReminderNotification::class,
        TaskUpdatedNotification::class,
        TicketAssignedNotification::class,
        TicketCreatedNotification::class,
        TicketUpdatedNotification::class,
    ];

    public function boot(): void
    {
        Event::listen(MigrationsEnded::class, fn () => TableColumnCache::flush());

        Event::listen(JobQueued::class, function (JobQueued $event): void {
            QueueMonitorManager::handle($event);
        });

        Event::listen(
            'eloquent.created: ' . resolve_static(Comment::class, 'class'),
            resolve_static(CommentCreatedListener::class, 'class')
        );

        /** @var QueueManager $manager */
        $manager = app(QueueManager::class);

        $manager->before(static function (JobProcessing $event): void {
            QueueMonitorManager::handle($event);
        });

        $manager->after(static function (JobProcessed $event): void {
            QueueMonitorManager::handle($event);

            $command = data_get($event->job->payload(), 'data.command');

            if (! is_string($command)) {
                return;
            }

            try {
                $job = unserialize($command);
            } catch (Throwable) {
                return;
            }

            if (! in_array(TracksSchedule::class, class_uses_recursive($job))
                || is_null($job->scheduleId)
            ) {
                return;
            }

            $schedule = resolve_static(Schedule::class, 'query')
                ->whereKey($job->scheduleId)
                ->first();

            if (! $schedule) {
                return;
            }

            if ($schedule->recurrences) {
                $schedule->current_recurrence++;
            }

            $schedule->last_success = now();
            $schedule->save();
        });

        $manager->failing(static function (JobFailed $event): void {
            QueueMonitorManager::handle($event);
        });

        $manager->exceptionOccurred(static function (JobExceptionOccurred $event): void {
            QueueMonitorManager::handle($event);
        });

        $this->app->resolving(Date::class, function (Date $component): void {
            $component->start = Carbon::getWeekStartsAt();

            if ($component->format !== 'YYYY-MM-DD') {
                return;
            }

            if ($format = $this->localeFormat('L')) {
                $component->format = $format;
            }
        });

        // Stored times are always H:i, a twelve hour picker would write "02:00 PM" into them.
        $this->app->resolving(Time::class, function (Time $component): void {
            $component->format = '24';
        });
    }

    protected function localeFormat(string $key): ?string
    {
        $locale = app()->getLocale();

        return data_get(Translator::get($locale)->getMessages(), $locale . '.formats.' . $key);
    }
}
