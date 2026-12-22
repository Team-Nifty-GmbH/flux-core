<?php

use FluxErp\Actions\CalendarEvent\UpdateCalendarEvent;
use FluxErp\Models\Calendar;
use FluxErp\Models\CalendarEvent;

beforeEach(function (): void {
    $this->actingAs($this->user, 'web');

    $this->calendar = Calendar::factory()->create();
    $this->user->calendars()->attach($this->calendar->getKey(), ['permission' => 'owner']);
});

test('confirm option this on an event without repeat updates the event itself', function (): void {
    $event = CalendarEvent::factory()->create([
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Old',
        'start' => '2026-12-18 10:00:00',
        'end' => '2026-12-18 11:00:00',
        'repeat' => null,
    ]);

    $result = UpdateCalendarEvent::make([
        'id' => $event->getKey(),
        'title' => 'New',
        'start' => '2026-12-18 14:00:00',
        'end' => '2026-12-18 15:00:00',
        'confirm_option' => 'this',
        'original_start' => '2026-12-18 10:00:00',
    ])->validate()->execute();

    $event->refresh();
    expect($result['created'])->toBeNull()
        ->and($event->title)->toBe('New')
        ->and($event->start->toDateTimeString())->toBe('2026-12-18 14:00:00')
        ->and($event->excluded)->toBeEmpty()
        ->and(CalendarEvent::query()->where('calendar_id', $this->calendar->getKey())->count())->toBe(1);
});

test('confirm option this on a repeating event still splits off the one occurrence', function (): void {
    $event = CalendarEvent::factory()->create([
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Weekly',
        'start' => '2026-12-18 10:00:00',
        'end' => '2026-12-18 11:00:00',
        'repeat' => '+1 days',
    ]);

    $result = UpdateCalendarEvent::make([
        'id' => $event->getKey(),
        'calendar_id' => $this->calendar->getKey(),
        'title' => 'Moved',
        'start' => '2026-12-25 14:00:00',
        'end' => '2026-12-25 15:00:00',
        'confirm_option' => 'this',
        'original_start' => '2026-12-25 10:00:00',
    ])->validate()->execute();

    expect($event->refresh()->excluded)->toBe(['2026-12-25 10:00:00'])
        ->and($event->title)->toBe('Weekly')
        ->and($result['created']?->title)->toBe('Moved');
});
