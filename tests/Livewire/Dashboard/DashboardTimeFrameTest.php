<?php

use Carbon\CarbonImmutable;
use FluxErp\Actions\Setting\UpdateSetting;
use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Forms\Settings\CoreSettingsForm;
use FluxErp\Settings\CoreSettings;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

test('the dashboard opens with the time frame set in the core settings', function (): void {
    $settings = app(CoreSettings::class);
    $settings->dashboard_time_frame = TimeFrameEnum::Last90Days;
    $settings->save();

    Livewire::test(Dashboard::class)
        ->assertSet('params.timeFrame', TimeFrameEnum::Last90Days);
});

test('the dashboard opens with this month by default', function (): void {
    Livewire::test(Dashboard::class)
        ->assertSet('params.timeFrame', TimeFrameEnum::ThisMonth);
});

test('the last 90 days run up to now and compare with the 90 days before', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:30:00'));

    [$start, $end] = TimeFrameEnum::getRange(TimeFrameEnum::Last90Days);
    [$previousStart, $previousEnd] = TimeFrameEnum::getPreviousRange(TimeFrameEnum::Last90Days);

    expect($start->toDateTimeString())->toBe('2026-09-04 00:00:00')
        ->and($end->toDateTimeString())->toBe('2026-12-02 10:30:00')
        ->and($previousStart->toDateTimeString())->toBe('2026-06-06 00:00:00')
        ->and($previousEnd->toDateString())->toBe('2026-09-03')
        ->and(TimeFrameEnum::getUnit(TimeFrameEnum::Last90Days))->toBe('week');
});

test('the default time frame cannot be custom', function (): void {
    expect(collect(CoreSettingsForm::timeFrameOptions())->pluck('value'))
        ->toContain(TimeFrameEnum::Last90Days)
        ->not->toContain(TimeFrameEnum::Custom);
});

test('the default time frame cannot be saved as custom', function (): void {
    expect(fn () => UpdateSetting::make([
        'settings_class' => CoreSettings::class,
        'dashboard_time_frame' => TimeFrameEnum::Custom,
    ])->validate())->toThrow(ValidationException::class);

    expect(app(CoreSettings::class)->dashboard_time_frame)->toBe(TimeFrameEnum::ThisMonth);
});
