<?php

namespace FluxErp\Livewire\MyEmployeeProfile;

use Carbon\Carbon;
use FluxErp\Livewire\DataTables\WorkTimeList;
use FluxErp\Settings\CoreSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class WorkTimes extends WorkTimeList
{
    public array $columnLabels = [
        'recorded_started_at' => 'Recorded Start',
        'recorded_ended_at' => 'Recorded End',
        'started_at' => 'Current Start',
        'ended_at' => 'Current End',
    ];

    public array $enabledCols = [
        'is_pause',
        'recorded_started_at',
        'recorded_ended_at',
        'started_at',
        'ended_at',
        'corrections',
    ];

    public array $formatters = [
        'recorded_started_at' => 'datetime',
        'recorded_ended_at' => 'datetime',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'paused_time_ms' => 'duration',
        'total_time_ms' => 'duration',
    ];

    public bool $hasNoRedirect = true;

    // An export reads the columns from the database, the recorded times are not stored there.
    public bool $isExportable = false;

    public bool $orderAsc = false;

    public string $orderBy = 'started_at';

    protected function getBuilder(Builder $builder): Builder
    {
        $employeeId = app(CoreSettings::class)->show_work_time_corrections
            ? auth()->user()?->employee?->getKey()
            : null;

        // Never compare with null, that would match the work times without an employee.
        if (is_null($employeeId)) {
            return $builder->whereRaw('1 = 0');
        }

        return $builder
            ->withTrashed()
            ->where('employee_id', $employeeId)
            ->where('is_daily_work_time', true)
            ->with('activitiesAsSubject.causer');
    }

    protected function augmentItemArray(array &$itemArray, Model $item): void
    {
        $history = $item->timeHistory();

        $itemArray['recorded_started_at'] = $history['started_at']?->toJSON();
        $itemArray['recorded_ended_at'] = $history['ended_at']?->toJSON();
        $itemArray['corrections'] = new HtmlString(
            collect($history['corrections'])
                ->flatMap(fn (array $correction): array => $this->describeCorrection($correction))
                ->map(fn (string $line): string => '<div>' . e($line) . '</div>')
                ->implode("\n")
        );

        if ($item->trashed()) {
            $itemArray['started_at'] = null;
            $itemArray['ended_at'] = null;
        }
    }

    protected function describeCorrection(array $correction): array
    {
        $lines = [
            $this->formatTime(data_get($correction, 'created_at'), 'L LT')
                . ', '
                . (data_get($correction, 'causer')?->getLabel() ?? __('System')),
        ];

        if (data_get($correction, 'event') === 'deleted') {
            $lines[] = __('Entry deleted');
        } elseif (data_get($correction, 'event') === 'restored') {
            $lines[] = __('Entry restored');
        }

        foreach (data_get($correction, 'changes') ?? [] as $attribute => $change) {
            $isPause = $attribute === 'paused_time_ms';
            $old = data_get($change, 'old');
            $new = data_get($change, 'new');
            // The day is only worth reading when it changed.
            $format = (
                ! $isPause
                && $old
                && $new
                && ! $this->toDisplay($old)->isSameDay($this->toDisplay($new))
            )
                ? 'L LT'
                : 'LT';

            $label = match ($attribute) {
                'started_at' => __('Start'),
                'ended_at' => __('End'),
                default => __('Break'),
            };

            $lines[] = $label . ' '
                . ($isPause ? $this->formatPause($old) : $this->formatTime($old, $format))
                . ' → '
                . ($isPause ? $this->formatPause($new) : $this->formatTime($new, $format));
        }

        return $lines;
    }

    protected function formatPause(int $milliseconds): string
    {
        return __(':minutes min', ['minutes' => intdiv($milliseconds, 60000)]);
    }

    protected function formatTime(?Carbon $time, string $format): string
    {
        return $time ? $this->toDisplay($time)->isoFormat($format) : __('open');
    }

    protected function toDisplay(Carbon $time): Carbon
    {
        return $time->copy()->setTimezone($this->getDisplayTimezone())->locale(app()->getLocale());
    }
}
