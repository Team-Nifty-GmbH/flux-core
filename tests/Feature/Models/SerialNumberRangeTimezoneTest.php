<?php

use FluxErp\Models\SerialNumberRange;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-31 23:30:00', 'UTC'));
    config(['app.timezone' => 'UTC']);

    $this->range = app(SerialNumberRange::class)->fill([
        'prefix' => ':current_year/:current_year_short/:current_quarter/:current_month/:current_week/:current_day-',
        'current_number' => 7,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('the date placeholders of a serial number follow the display timezone', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    expect($this->range->getCurrentStyled())->toBe('2027/27/1/01/53/01-7');
});

test('the date placeholders of a serial number use the app timezone without a display timezone', function (): void {
    config(['flux.display_timezone' => null]);

    expect($this->range->getCurrentStyled())->toBe('2026/26/4/12/53/31-7');
});
