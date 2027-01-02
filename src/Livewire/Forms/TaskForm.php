<?php

namespace FluxErp\Livewire\Forms;

use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Task\CreateTask;
use FluxErp\Actions\Task\DeleteTask;
use FluxErp\Actions\Task\UpdateTask;
use FluxErp\Models\Task;
use FluxErp\Settings\ReminderSettings;
use FluxErp\Support\Livewire\Attributes\ExcludeFromActionData;
use FluxErp\Traits\Livewire\Form\SupportsAutoRender;
use Livewire\Attributes\Locked;
use TeamNiftyGmbH\DataTable\Formatters\DurationFormatter;

class TaskForm extends FluxForm
{
    use SupportsAutoRender;

    #[ExcludeFromActionData, Locked]
    public ?string $booked_time = null;

    public ?string $budget = null;

    public array $categories = [];

    public ?string $description = null;

    public ?string $due_date = null;

    public ?string $due_time = null;

    public bool $has_due_reminder = false;

    public ?int $due_reminder_minutes_before = null;

    public bool $has_start_reminder = false;

    public ?int $start_reminder_minutes_before = null;

    #[Locked]
    public ?int $id = null;

    public ?int $model_id = null;

    public ?string $model_type = null;

    #[Locked]
    public ?string $modelLabel = null;

    #[Locked]
    public ?string $modelUrl = null;

    public ?string $name = null;

    public ?int $priority = 0;

    public ?int $project_id = null;

    public ?int $responsible_user_id = null;

    public ?string $start_date = null;

    public ?string $start_time = null;

    public string $state = 'open';

    public array $tags = [];

    public ?string $time_budget = null;

    public array $users = [];

    public function fill($values): void
    {
        if ($values instanceof Task) {
            $values->loadMissing(['tags:id', 'categories:id', 'users:id']);
            $bookedTimeMs = $values->workTimes()->sum('total_time_ms');

            $values = $values->toArray();
            $values['booked_time'] = app(DurationFormatter::class)->format($bookedTimeMs);
            $values['tags'] = array_column($values['tags'] ?? [], 'id');
            $values['categories'] = array_column($values['categories'] ?? [], 'id');
            $values['users'] = array_column($values['users'] ?? [], 'id');
        }

        parent::fill($values);
    }

    public function reset(...$properties): void
    {
        parent::reset(...$properties);

        $this->responsible_user_id ??= auth()?->id();
        $this->users = $this->users ?: array_filter([auth()?->id()]);

        $this->has_due_reminder = app(ReminderSettings::class)->has_end_reminder;
        $this->has_start_reminder = app(ReminderSettings::class)->has_start_reminder;
        $this->due_reminder_minutes_before = app(ReminderSettings::class)->end_reminder_minutes_before;
        $this->start_reminder_minutes_before = app(ReminderSettings::class)->start_reminder_minutes_before;
    }

    protected function getActions(): array
    {
        return [
            'create' => CreateTask::class,
            'update' => UpdateTask::class,
            'delete' => DeleteTask::class,
        ];
    }

    protected function makeAction(string $name, ?array $data = null): FluxAction
    {
        if (! is_null($this->time_budget) && preg_match('/[0-9]*/', $this->time_budget)) {
            $this->time_budget = $this->time_budget . ':00';
        }

        if (is_null($data)) {
            $data = $this->toActionData();
        }

        return parent::makeAction($name, $data);
    }
}
