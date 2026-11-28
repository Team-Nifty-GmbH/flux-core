<?php

namespace FluxErp\Notifications\Employee;

use FluxErp\Contracts\RoutableToastNotification;
use FluxErp\Models\Employee;
use FluxErp\Notifications\Notification;
use FluxErp\Support\Notification\ToastNotification\NotificationAction;
use FluxErp\Support\Notification\ToastNotification\ToastNotification;
use FluxErp\Traits\Makeable;
use FluxErp\Traits\Notification\DelegatesToToastNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Str;

class EmployeeDeadlineNotification extends Notification implements RoutableToastNotification, ShouldQueue
{
    use DelegatesToToastNotification, Makeable, Queueable;

    public function __construct(public Employee $employee, public string $field) {}

    public function getRoute(): ?string
    {
        return $this->employee->getUrl();
    }

    public function toToastNotification(object $notifiable): ToastNotification
    {
        return ToastNotification::make()
            ->notifiable($notifiable)
            ->title(__(':deadline of :employee ends soon', [
                'deadline' => __(Str::headline($this->field)),
                'employee' => $this->employee->name,
            ]))
            ->description($this->employee->{$this->field}?->toDateString())
            ->accept(
                NotificationAction::make()
                    ->label(__('View'))
                    ->url($this->getRoute())
            );
    }
}
