<?php

namespace FluxErp\Console\Commands\HumanResources;

use Cron\CronExpression;
use FluxErp\Actions\VacationCarryoverRule\ApplyVacationCarryover as ApplyVacationCarryoverAction;
use FluxErp\Console\Scheduling\Repeatable;
use Illuminate\Console\Command;

class ApplyVacationCarryover extends Command implements Repeatable
{
    protected $signature = 'flux:apply-vacation-carryover {year?}';

    protected $description = 'Book the vacation carryover into the given year and the expiry of unused carried over days';

    public static function defaultCron(): ?CronExpression
    {
        // Daily, so the expiry is booked on the expiry date of each rule
        return new CronExpression('30 0 * * *');
    }

    public static function description(): ?string
    {
        return 'Book the vacation carryover into the new year and the expiry of unused carried over days.';
    }

    public static function isRepeatable(): bool
    {
        return true;
    }

    public static function name(): string
    {
        return 'flux:apply-vacation-carryover';
    }

    public static function parameters(): array
    {
        return [];
    }

    public static function withoutOverlapping(): bool
    {
        return true;
    }

    public function handle(): int
    {
        $adjustments = ApplyVacationCarryoverAction::make(['year' => $this->argument('year')])
            ->validate()
            ->execute();

        $this->info($adjustments->count() . ' adjustments booked.');

        return self::SUCCESS;
    }
}
