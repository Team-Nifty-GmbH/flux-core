<?php

use FluxErp\Models\Address;
use FluxErp\Models\Calendar;
use FluxErp\Models\CalendarEvent;
use FluxErp\Models\Contact;
use FluxErp\Models\Pivots\Calendarable;
use FluxErp\Models\Task;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

function createCalendarWithOwner(array $attributes = []): Calendar
{
    $calendar = Calendar::factory()->create(array_merge([
        'has_repeatable_events' => false,
        'is_public' => false,
        'is_group' => false,
    ], $attributes));

    Calendarable::create([
        'calendar_id' => $calendar->getKey(),
        'calendarable_type' => test()->user->getMorphClass(),
        'calendarable_id' => test()->user->getKey(),
        'permission' => 'owner',
    ]);

    return $calendar;
}

function visitCalendar(): mixed
{
    $page = visit(route('calendars'))
        ->assertRoute('calendars')
        ->assertNoSmoke();

    waitForElement($page, '[calendar-root] .fc-view', 10000);

    return $page;
}

test('calendar page loads without js errors', function (): void {
    createCalendarWithOwner();

    visitCalendar()->assertNoJavascriptErrors();
});

test('event edit modal renders exactly one calendar-event component', function (): void {
    createCalendarWithOwner();

    $page = visitCalendar();

    $count = $page->script(<<<'JS'
        () => new Promise((resolve) => {
            const timeout = setTimeout(() => {
                const modal = document.querySelector('#edit-event-modal');
                if (!modal) {
                    resolve('no-modal');
                    return;
                }
                resolve(modal.querySelectorAll('[wire\\:name="features.calendar.calendar-event"]').length);
            }, 5000);
            const check = () => {
                const modal = document.querySelector('#edit-event-modal');
                if (!modal) { setTimeout(check, 200); return; }
                const count = modal.querySelectorAll('[wire\\:name="features.calendar.calendar-event"]').length;
                if (count > 0) {
                    clearTimeout(timeout);
                    setTimeout(() => {
                        resolve(modal.querySelectorAll('[wire\\:name="features.calendar.calendar-event"]').length);
                    }, 1000);
                } else {
                    setTimeout(check, 200);
                }
            };
            check();
        })
    JS);

    expect($count)->toBe(1, 'edit-event-modal must contain exactly one features.calendar.calendar-event component, found: ' . $count);
});

test('saving a new calendar event works without js errors', function (): void {
    createCalendarWithOwner();

    $page = visitCalendar();

    $start = Carbon::tomorrow()->setTime(14, 0);
    $page->script(<<<JS
        () => {
            window.Livewire.dispatch('calendar-date-click', {
                allDay: false,
                dateStr: '{$start->toIso8601String()}',
                view: {
                    type: 'timeGridWeek',
                    dateEnv: {
                        timeZone: Intl.DateTimeFormat().resolvedOptions().timeZone
                    }
                },
                trigger: 'date-click'
            });
        }
    JS);

    waitForElement($page, '[x-ref="autofocus"]');

    $page->script(<<<'JS'
        () => {
            const input = document.querySelector('[x-ref="autofocus"]');
            if (!input) throw new Error('Title input not found');
            input.value = 'Browser Test Event';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    JS);

    $page->wait(1)
        ->assertNoJavascriptErrors();
});

test('editing a calendar event opens modal and syncs via $wire.$set', function (): void {
    $calendar = createCalendarWithOwner(['has_repeatable_events' => true]);

    $start = Carbon::tomorrow()->setTime(10, 0);
    $event = CalendarEvent::factory()->create([
        'calendar_id' => $calendar->getKey(),
        'title' => 'LW4 Test Event',
        'start' => $start,
        'end' => $start->copy()->addHour(),
        'is_all_day' => false,
    ]);

    $page = visitCalendar();

    $eventId = $event->getKey();
    $calendarId = $calendar->getKey();
    $startIso = $event->start->toIso8601String();
    $endIso = $event->end->toIso8601String();

    $page->script(<<<JS
        () => {
            window.Livewire.dispatch('calendar-event-click', {
                event: {
                    id: '{$eventId}',
                    title: 'LW4 Test Event',
                    start: '{$startIso}',
                    end: '{$endIso}',
                    allDay: false,
                    extendedProps: {
                        is_editable: true,
                        is_repeatable: true,
                        has_repeats: false,
                        calendar_type: null,
                        calendar_id: {$calendarId}
                    }
                },
                trigger: 'event-click'
            });
        }
    JS);

    waitForElement($page, '#edit-event-modal');

    $page->assertNoJavascriptErrors();

    $title = $page->script(<<<'JS'
        () => new Promise((resolve, reject) => {
            const timeout = setTimeout(() => resolve('timeout'), 10000);
            const check = () => {
                const modal = document.querySelector('#edit-event-modal');
                if (!modal) { setTimeout(check, 200); return; }
                const wireEl = modal.querySelector('[wire\\:id]');
                if (!wireEl || !wireEl.__livewire) { setTimeout(check, 200); return; }
                const lw = wireEl.__livewire;
                const title = lw.$wire?.event?.title
                    || lw.$wire?.$get?.('event.title')
                    || null;
                if (title) {
                    clearTimeout(timeout);
                    resolve(title);
                } else {
                    setTimeout(check, 200);
                }
            };
            check();
        })
    JS);

    expect($title)->toContain('LW4 Test Event');
});

test('clicking a new date resets the event form', function (): void {
    createCalendarWithOwner();

    $page = visitCalendar();

    $start = Carbon::tomorrow()->setTime(14, 0);
    $page->script(<<<JS
        () => {
            window.Livewire.dispatch('calendar-date-click', {
                allDay: false,
                dateStr: '{$start->toIso8601String()}',
                view: {
                    type: 'timeGridWeek',
                    dateEnv: {
                        timeZone: Intl.DateTimeFormat().resolvedOptions().timeZone
                    }
                },
                trigger: 'date-click'
            });
        }
    JS);

    waitForElement($page, '[x-ref="autofocus"]');

    $page->script(<<<'JS'
        () => {
            const input = document.querySelector('[x-ref="autofocus"]');
            if (!input) throw new Error('Title input not found');
            input.value = 'First Event Title';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    JS);

    $page->wait(1);

    $page->script(<<<'JS'
        () => { $tsui.close.modal('edit-event-modal'); }
    JS);

    $page->wait(0.5);

    $newStart = Carbon::tomorrow()->addDay()->setTime(10, 0);
    $page->script(<<<JS
        () => {
            window.Livewire.dispatch('calendar-date-click', {
                allDay: false,
                dateStr: '{$newStart->toIso8601String()}',
                view: {
                    type: 'timeGridWeek',
                    dateEnv: {
                        timeZone: Intl.DateTimeFormat().resolvedOptions().timeZone
                    }
                },
                trigger: 'date-click'
            });
        }
    JS);

    waitForElement($page, '[x-ref="autofocus"]');

    $title = $page->script(<<<'JS'
        () => {
            const modal = document.querySelector('#edit-event-modal');
            if (!modal) return 'no-modal';
            const wireEl = modal.querySelector('[wire\\:id]');
            if (!wireEl || !wireEl.__livewire) return 'no-livewire';
            return wireEl.__livewire.$wire?.event?.title || '';
        }
    JS);

    expect($title)->toBe('', 'Event title was not reset — still contains data from previous event');

    $page->assertNoJavascriptErrors();
});

test('clicking different events shows correct data without one-behind lag', function (): void {
    $calendar = createCalendarWithOwner(['has_repeatable_events' => true]);

    $startA = Carbon::tomorrow()->setTime(10, 0);
    $eventA = CalendarEvent::factory()->create([
        'calendar_id' => $calendar->getKey(),
        'title' => 'Event Alpha',
        'start' => $startA,
        'end' => $startA->copy()->addHour(),
        'is_all_day' => false,
    ]);

    $startB = Carbon::tomorrow()->setTime(14, 0);
    $eventB = CalendarEvent::factory()->create([
        'calendar_id' => $calendar->getKey(),
        'title' => 'Event Beta',
        'start' => $startB,
        'end' => $startB->copy()->addHour(),
        'is_all_day' => false,
    ]);

    $page = visitCalendar();

    $calendarId = $calendar->getKey();

    $page->script(<<<JS
        () => {
            window.Livewire.dispatch('calendar-event-click', {
                event: {
                    id: '{$eventA->getKey()}',
                    title: 'Event Alpha',
                    start: '{$eventA->start->toIso8601String()}',
                    end: '{$eventA->end->toIso8601String()}',
                    allDay: false,
                    extendedProps: {
                        is_editable: true,
                        is_repeatable: true,
                        has_repeats: false,
                        calendar_type: null,
                        calendar_id: {$calendarId}
                    }
                },
                trigger: 'event-click'
            });
        }
    JS);

    waitForElement($page, '#edit-event-modal');

    $titleA = $page->script(<<<'JS'
        () => new Promise((resolve, reject) => {
            const timeout = setTimeout(() => resolve('timeout'), 10000);
            const check = () => {
                const modal = document.querySelector('#edit-event-modal');
                if (!modal) { setTimeout(check, 200); return; }
                const wireEl = modal.querySelector('[wire\\:id]');
                if (!wireEl || !wireEl.__livewire) { setTimeout(check, 200); return; }
                const title = wireEl.__livewire.$wire?.event?.title;
                if (title) {
                    clearTimeout(timeout);
                    resolve(title);
                } else {
                    setTimeout(check, 200);
                }
            };
            check();
        })
    JS);

    expect($titleA)->toBe('Event Alpha');

    $page->script("() => { \$tsui.close.modal('edit-event-modal'); }");
    $page->wait(0.5);

    $page->script(<<<JS
        () => {
            window.Livewire.dispatch('calendar-event-click', {
                event: {
                    id: '{$eventB->getKey()}',
                    title: 'Event Beta',
                    start: '{$eventB->start->toIso8601String()}',
                    end: '{$eventB->end->toIso8601String()}',
                    allDay: false,
                    extendedProps: {
                        is_editable: true,
                        is_repeatable: true,
                        has_repeats: false,
                        calendar_type: null,
                        calendar_id: {$calendarId}
                    }
                },
                trigger: 'event-click'
            });
        }
    JS);

    waitForElement($page, '#edit-event-modal');

    $titleB = $page->script(<<<'JS'
        () => new Promise((resolve, reject) => {
            const timeout = setTimeout(() => resolve('timeout'), 10000);
            const check = () => {
                const modal = document.querySelector('#edit-event-modal');
                if (!modal) { setTimeout(check, 200); return; }
                const wireEl = modal.querySelector('[wire\\:id]');
                if (!wireEl || !wireEl.__livewire) { setTimeout(check, 200); return; }
                const title = wireEl.__livewire.$wire?.event?.title;
                if (title && title !== 'Event Alpha') {
                    clearTimeout(timeout);
                    resolve(title);
                } else if (title === 'Event Alpha') {
                    clearTimeout(timeout);
                    resolve('Event Alpha');
                } else {
                    setTimeout(check, 200);
                }
            };
            check();
        })
    JS);

    expect($titleB)->toBe('Event Beta', 'One-behind bug: modal shows previous event data instead of current');

    $page->assertNoJavascriptErrors();
});

test('dragging a recurring calendar event opens confirm dialog with save options', function (): void {
    $calendar = createCalendarWithOwner(['has_repeatable_events' => true]);

    $start = Carbon::tomorrow()->setTime(10, 0);
    $event = CalendarEvent::factory()->create([
        'calendar_id' => $calendar->getKey(),
        'title' => 'Recurring Event',
        'start' => $start,
        'end' => $start->copy()->addHour(),
        'is_all_day' => false,
    ]);

    $page = visitCalendar();

    $eventId = $event->getKey();
    $calendarId = $calendar->getKey();
    $newStart = $start->copy()->addDay();
    $newEnd = $newStart->copy()->addHour();

    // Simulate drag-drop of a recurring event instance: id "<id>|<repetition>"
    // signals to the form that the dragged event was repeatable.
    $page->script(<<<JS
        () => {
            window.Livewire.dispatch('calendar-event-change', {
                event: {
                    id: '{$eventId}|0',
                    title: 'Recurring Event',
                    start: '{$newStart->toIso8601String()}',
                    end: '{$newEnd->toIso8601String()}',
                    allDay: false,
                    extendedProps: {
                        is_editable: true,
                        is_repeatable: true,
                        has_repeats: true,
                        calendar_type: null,
                        calendar_id: {$calendarId}
                    }
                },
                trigger: 'event-change'
            });
        }
    JS);

    waitForElement($page, '#confirm-dialog');
    waitForElement($page, '#future-event-radio');
    waitForElement($page, '#all-event-radio');

    $page->assertNoJavascriptErrors();

    expect($event->fresh()->start->toDateTimeString())
        ->toBe($start->toDateTimeString(), 'Event must not be saved before user confirms which occurrences to update');
});

test('dragging a non-recurring calendar event saves immediately without confirm dialog', function (): void {
    $calendar = createCalendarWithOwner();

    $start = Carbon::tomorrow()->setTime(10, 0);
    $event = CalendarEvent::factory()->create([
        'calendar_id' => $calendar->getKey(),
        'title' => 'Single Event',
        'start' => $start,
        'end' => $start->copy()->addHour(),
        'is_all_day' => false,
    ]);

    $page = visitCalendar();

    $eventId = $event->getKey();
    $calendarId = $calendar->getKey();
    $newStart = $start->copy()->addDay();
    $newEnd = $newStart->copy()->addHour();

    $page->script(<<<JS
        () => {
            window.Livewire.dispatch('calendar-event-change', {
                event: {
                    id: '{$eventId}',
                    title: 'Single Event',
                    start: '{$newStart->toIso8601String()}',
                    end: '{$newEnd->toIso8601String()}',
                    allDay: false,
                    extendedProps: {
                        is_editable: true,
                        is_repeatable: false,
                        has_repeats: false,
                        calendar_type: null,
                        calendar_id: {$calendarId}
                    }
                },
                trigger: 'event-change'
            });
        }
    JS);

    $page->wait(2);

    expect($event->fresh()->start->toDateTimeString())
        ->toBe($newStart->toDateTimeString(), 'Non-recurring drag-drop must still save immediately');

    $page->assertNoJavascriptErrors();
});

test('toggling a calendar sends only the ids of the active calendars', function (): void {
    createCalendarWithOwner();

    $page = visitCalendar();

    $page->script(<<<'JS'
        () => {
            if (window.toggleProbe) {
                return;
            }

            const calendar = Alpine.$data(document.querySelector('[calendar-root]')).calendar;
            window.toggleProbe = { unchecked: calendar.getEventSources()[0].id, calls: [] };

            const originalFetch = window.fetch;
            window.fetch = (input, init) => {
                const calls = (JSON.parse(init?.body || '{}').components || [])
                    .flatMap((component) => component.calls || [])
                    .filter((call) => call.method === 'toggleEventSource')
                    .map((call) => call.params[0]);

                if (calls.length) {
                    return originalFetch(input, init).then((response) => {
                        window.toggleProbe.status = response.status;
                        window.toggleProbe.calls.push(...calls);

                        return response;
                    });
                }

                return originalFetch(input, init);
            };

            const tree = document.querySelector('[x-on\\:folder-tree-uncheck]');
            tree.dispatchEvent(new CustomEvent('folder-tree-uncheck', { detail: { id: window.toggleProbe.unchecked } }));
            tree.dispatchEvent(new CustomEvent('folder-tree-check-updated'));

            window.toggleProbe.sources = calendar.getEventSources().map((source) => source.id);
        }
    JS);

    waitForCondition($page, '() => window.toggleProbe.calls.length > 0');

    $probe = $page->script('() => window.toggleProbe');

    expect($probe['status'])->toBe(200)
        ->and($probe['sources'])->not->toBeEmpty()->not->toContain($probe['unchecked'])
        ->and(end($probe['calls']))->toBe(array_map(fn (string $id): array => ['publicId' => $id], $probe['sources']));
});

test('unchecking a calendar group stores the active calendars in a single call', function (): void {
    $other = createCalendarWithOwner();
    $group = createCalendarWithOwner();
    $groupIds = [(string) $group->getKey()];

    foreach (range(1, 55) as $ignored) {
        $groupIds[] = (string) createCalendarWithOwner(['parent_id' => $group->getKey()])->getKey();
    }

    $page = visitCalendar();

    waitForCondition(
        $page,
        "() => Alpine.\$data(document.querySelector('[calendar-root]')).calendar.getEventSourceById('{$other->getKey()}')"
    );

    $page->script(<<<JS
        () => {
            if (window.groupProbe) {
                return;
            }

            window.groupProbe = { requests: [] };

            const originalFetch = window.fetch;
            window.fetch = (input, init) => {
                const calls = (JSON.parse(init?.body || '{}').components || [])
                    .flatMap((component) => component.calls || [])
                    .filter((call) => call.method === 'toggleEventSource');

                if (calls.length) {
                    return originalFetch(input, init).then((response) => {
                        window.groupProbe.requests.push({ calls: calls.length, status: response.status });
                        window.groupProbe.stored = calls[0].params[0].map((source) => String(source.publicId));

                        return response;
                    });
                }

                return originalFetch(input, init);
            };

            const tree = [...document.querySelectorAll('[x-data]')]
                .map((element) => Alpine.\$data(element))
                .find((data) => typeof data.toggleCheck === 'function');
            const find = (nodes) => nodes.reduce(
                (found, node) => found
                    ?? (String(node.id) === '{$group->getKey()}' ? node : find(node.children || [])),
                null,
            );

            tree.toggleCheck(find(tree.tree), false);

            window.groupProbe.sources = Alpine.\$data(document.querySelector('[calendar-root]')).calendar
                .getEventSources()
                .map((source) => String(source.id));
        }
    JS);

    waitForCondition($page, '() => window.groupProbe.requests.length > 0');

    $probe = $page->script('() => window.groupProbe');

    expect($probe['requests'])->toBe([['calls' => 1, 'status' => 200]])
        ->and($probe['stored'])->toBe($probe['sources'])
        ->toContain((string) $other->getKey())
        ->and(array_intersect($probe['stored'], $groupIds))->toBeEmpty();
});

test('calendar uses the locale data of the user language', function (): void {
    $language = FluxErp\Models\Language::query()->firstOrCreate(
        ['language_code' => 'de'],
        FluxErp\Models\Language::factory()->make(['language_code' => 'de'])->toArray()
    );
    $this->user->update(['language_id' => $language->getKey()]);

    $calendar = createCalendarWithOwner();

    $start = Carbon::today()->setTime(10, 0);
    foreach (range(1, 10) as $i) {
        CalendarEvent::factory()->create([
            'calendar_id' => $calendar->getKey(),
            'title' => 'Locale Event ' . $i,
            'start' => $start,
            'end' => $start->copy()->addHour(),
            'is_all_day' => false,
        ]);
    }

    $moreLinkText = visitCalendar()->script(<<<'JS'
        () => new Promise((resolve) => {
            const started = Date.now();
            const check = () => {
                const link = document
                    .querySelector('[calendar-root]')
                    ?.innerText.match(/\+ ?(\d+ )?\S+( \d+)?/)?.[0];

                if (link || Date.now() - started > 10000) {
                    resolve(link ?? '');
                    return;
                }

                setTimeout(check, 200);
            };
            check();
        })
    JS);

    expect($moreLinkText)
        ->toContain('weitere')
        ->not->toContain('more');
});

test('calendar entries show titles as text and keep state badges', function (): void {
    $title = 'Müller & Söhne <b>Aufbau</b> &amp;';
    $start = Carbon::now()->startOfMonth()->addDays(9)->setTime(10, 0);

    $calendar = createCalendarWithOwner(['name' => 'Büro & <i>Lager</i>']);
    CalendarEvent::factory()->create([
        'calendar_id' => $calendar->getKey(),
        'title' => $title,
        'start' => $start,
        'end' => $start->copy()->addHour(),
        'is_all_day' => false,
        'repeat' => null,
        'extended_props' => ['appendTitle' => '<b>A & B</b>'],
    ]);
    $task = Task::factory()->create([
        'name' => 'Task ' . $title,
        'start_date' => $start->copy()->addDay(),
        'due_date' => $start->copy()->addDay(),
    ]);
    $address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'company' => null,
        'firstname' => 'Jörg <u>',
        'lastname' => 'Groß & Klein',
        'date_of_birth' => $start->copy()->addDays(2)->subYears(40),
    ]);
    $expectedTitles = json_encode([$title, $task->name, $address->name . ' (40)']);

    $page = visitCalendar();

    $result = $page->script(<<<JS
        () => new Promise((resolve) => {
            const expectedTitles = {$expectedTitles};
            const started = Date.now();
            const check = () => {
                const entries = [
                    ...document.querySelectorAll('[calendar] span.truncate'),
                ].map((title) => {
                    const appended = title.parentNode.parentNode.querySelector(
                        '.shrink-0.mr-1',
                    );

                    return {
                        title: title.textContent,
                        titleElements: [...title.children].map(
                            (element) => element.className,
                        ),
                        appended: appended?.textContent.trim() ?? null,
                        appendedElements: appended?.childElementCount ?? 0,
                    };
                });

                const isComplete = expectedTitles.every((expected) =>
                    entries.some((entry) => entry.title === expected),
                );

                if (!isComplete && Date.now() - started < 15000) {
                    setTimeout(check, 200);

                    return;
                }

                resolve({
                    entries: entries,
                    calendars: [
                        ...document.querySelectorAll('.tree .truncate'),
                    ].map((name) => name.textContent),
                });
            };
            check();
        })
    JS);

    $entries = collect(data_get($result, 'entries'))->keyBy('title');

    expect($entries->get($title))->toBe([
        'title' => $title,
        'titleElements' => [],
        'appended' => '<b>A & B</b>',
        'appendedElements' => 0,
    ])
        ->and($entries->get($task->name))->toBe([
            'title' => $task->name,
            'titleElements' => [],
            'appended' => __(Str::headline($task->state->__toString())),
            'appendedElements' => 1,
        ])
        ->and($entries->get($address->name . ' (40)'))->toBe([
            'title' => $address->name . ' (40)',
            'titleElements' => ['ph ph-gift mr-1'],
            'appended' => null,
            'appendedElements' => 0,
        ])
        ->and(data_get($result, 'calendars'))->toContain('Büro & <i>Lager</i>');
});
