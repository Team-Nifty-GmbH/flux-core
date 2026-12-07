<?php

use FluxErp\Actions\CalendarEvent\CreateCalendarEvent;
use FluxErp\Models\Calendar;
use FluxErp\Models\CalendarEvent;

beforeEach(function (): void {
    $this->calendar = Calendar::factory()->create();
});

test('create calendar event', function (): void {
    $event = CreateCalendarEvent::make([
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Team Meeting',
        'start' => '2026-04-10 09:00:00',
        'end' => '2026-04-10 10:00:00',
    ])->validate()->execute();

    expect($event)->toBeInstanceOf(CalendarEvent::class)
        ->title->toBe('Team Meeting');
});

test('create calendar event requires calendar_id title start end', function (): void {
    CreateCalendarEvent::assertValidationErrors([], ['calendar_id', 'title', 'start', 'end']);
});

test('create calendar event end must be after start', function (): void {
    CreateCalendarEvent::assertValidationErrors([
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Invalid',
        'start' => '2026-04-10 10:00:00',
        'end' => '2026-04-10 09:00:00',
    ], 'end');
});

test('create calendar event rejects a weekly repeat without weekday', function (): void {
    CreateCalendarEvent::assertValidationErrors([
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Weekly',
        'start' => '2026-04-10 09:00:00',
        'end' => '2026-04-10 10:00:00',
        'repeat' => '+1 weeks',
    ], 'repeat.weekdays');
});

test('a stored weekly repeat without weekday renders as calendar event object', function (): void {
    $event = CalendarEvent::factory()->create([
        'calendar_id' => $this->calendar->getKey(),
        'start' => '2026-04-10 09:00:00',
        'end' => '2026-04-10 10:00:00',
        'repeat' => '+2 weeks',
    ]);

    $object = $event->toCalendarEventObject();

    expect(data_get($object, 'unit'))->toBe('weeks')
        ->and(data_get($object, 'interval'))->toBe(2)
        ->and(data_get($object, 'weekdays'))->toBe([]);
});
