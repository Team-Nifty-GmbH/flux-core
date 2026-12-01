<?php

namespace FluxErp\Notifications\Employee;

use FluxErp\Contracts\RoutableToastNotification;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Notifications\Notification;
use FluxErp\Support\Notification\ToastNotification\NotificationAction;
use FluxErp\Support\Notification\ToastNotification\ToastNotification;
use FluxErp\Traits\Makeable;
use FluxErp\Traits\Notification\DelegatesToToastNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Str;

class EmployeeChangeRequestRejectedNotification extends Notification implements RoutableToastNotification, ShouldQueue
{
    use DelegatesToToastNotification, Makeable, Queueable;

    public function __construct(public EmployeeChangeRequest $changeRequest) {}

    public function getRoute(): ?string
    {
        return route('human-resources.my-employee-profile');
    }

    public function toToastNotification(object $notifiable): ToastNotification
    {
        return ToastNotification::make()
            ->notifiable($notifiable)
            ->title(__('Your change request was rejected'))
            ->description(
                collect(array_keys($this->changeRequest->data ?? []))
                    ->map(
                        fn (string $attribute): string => __(Str::headline(Str::chopEnd($attribute, '_id')))
                    )
                    ->implode(', ')
            )
            ->accept(
                NotificationAction::make()
                    ->label(__('View'))
                    ->url($this->getRoute())
            );
    }
}
