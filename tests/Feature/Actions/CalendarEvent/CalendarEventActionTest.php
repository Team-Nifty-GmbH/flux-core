<?php

use FluxErp\Actions\CalendarEvent\CreateCalendarEvent;
use FluxErp\Actions\CalendarEvent\UpdateCalendarEvent;
use FluxErp\Enums\CalendarEventStatusEnum;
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

test('a stored appendTitle is passed to the calendar as text', function (): void {
    $event = CalendarEvent::factory()->create([
        'calendar_id' => $this->calendar->getKey(),
        'extended_props' => ['appendTitle' => '<b>A & B</b>'],
    ]);

    expect(data_get($event->toCalendarEventObject(), 'extendedProps.appendTitle'))
        ->toBe('&lt;b&gt;A &amp; B&lt;/b&gt;');
});

test('create calendar event stores location status and reminder', function (): void {
    $event = CreateCalendarEvent::make([
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Site visit',
        'start' => '2026-04-10 09:00:00',
        'end' => '2026-04-10 10:00:00',
        'location' => 'Main Street 1, Springfield',
        'status' => 'tentative',
        'reminder_minutes' => 15,
    ])->validate()->execute();

    $event->refresh();

    expect($event->location)->toBe('Main Street 1, Springfield')
        ->and($event->status->value)->toBe(CalendarEventStatusEnum::Tentative)
        ->and($event->reminder_minutes)->toBe(15);

    $object = $event->toCalendarEventObject();

    expect(data_get($object, 'location'))->toBe('Main Street 1, Springfield')
        ->and(data_get($object, 'status'))->toBe('tentative')
        ->and(data_get($object, 'reminder_minutes'))->toBe(15);
});

test('a calendar event without status is busy', function (): void {
    $event = CreateCalendarEvent::make([
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Plain',
        'start' => '2026-04-10 09:00:00',
        'end' => '2026-04-10 10:00:00',
    ])->validate()->execute();

    expect($event->refresh()->status->value)->toBe(CalendarEventStatusEnum::Busy)
        ->and(data_get($event->toCalendarEventObject(), 'status'))->toBe('busy');
});

test('create calendar event rejects an unknown status and a reminder out of range', function (): void {
    CreateCalendarEvent::assertValidationErrors([
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Invalid',
        'start' => '2026-04-10 09:00:00',
        'end' => '2026-04-10 10:00:00',
        'status' => 'sleeping',
        'reminder_minutes' => -5,
    ], ['status', 'reminder_minutes']);

    CreateCalendarEvent::assertValidationErrors([
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Invalid',
        'start' => '2026-04-10 09:00:00',
        'end' => '2026-04-10 10:00:00',
        'reminder_minutes' => 4294967296,
    ], 'reminder_minutes');

    expect(CalendarEvent::query()->where('title', 'Invalid')->exists())->toBeFalse();
});

test('update calendar event changes location status and reminder', function (): void {
    $event = CalendarEvent::factory()->create([
        'calendar_id' => $this->calendar->getKey(),
        'start' => '2026-04-10 09:00:00',
        'end' => '2026-04-10 10:00:00',
    ]);

    UpdateCalendarEvent::make([
        'id' => $event->getKey(),
        'confirm_option' => 'all',
        'location' => 'https://zoom.us/j/123',
        'status' => 'free',
        'reminder_minutes' => 30,
    ])->validate()->execute();

    $event->refresh();

    expect($event->location)->toBe('https://zoom.us/j/123')
        ->and($event->status->value)->toBe(CalendarEventStatusEnum::Free)
        ->and($event->reminder_minutes)->toBe(30);
});
