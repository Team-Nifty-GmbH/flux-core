<?php

use FluxErp\Livewire\Features\Notifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Notifications::class)
        ->assertOk();
});

test('recomputes the unread count when notifications change', function (): void {
    $component = Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->assertSet('unread', 0);

    $this->user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'test',
        'data' => [],
    ]);

    $component->dispatch('notifications-changed')
        ->assertSet('unread', 1);
});

function createNotification(FluxErp\Models\User $user, array $data = []): FluxErp\Models\Notification
{
    return FluxErp\Models\Notification::query()->create([
        'id' => (string) Str::uuid(),
        'type' => 'test',
        'notifiable_type' => $user->getMorphClass(),
        'notifiable_id' => $user->getKey(),
        'data' => $data,
    ]);
}

test('accept notify ignores a notification of another user', function (): void {
    $notification = createNotification(
        FluxErp\Models\User::factory()->create(),
        ['accept' => ['url' => 'https://example.com/foreign']]
    );

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('acceptNotify', $notification->getKey())
        ->assertNoRedirect();

    expect($notification->refresh()->read_at)->toBeNull();
});

test('accept notify marks an own notification as read and redirects', function (): void {
    $notification = createNotification($this->user, ['accept' => ['url' => 'https://example.com/own']]);

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('acceptNotify', $notification->getKey())
        ->assertRedirect('https://example.com/own');

    expect($notification->refresh()->read_at)->not->toBeNull();
});

test('mark as read ignores a notification of another user', function (): void {
    $notification = createNotification(FluxErp\Models\User::factory()->create());

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('markAsRead', $notification->getKey());

    expect($notification->refresh()->read_at)->toBeNull();
});

test('mark as read marks an own notification as read', function (): void {
    $notification = createNotification($this->user);

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('markAsRead', $notification->getKey());

    expect($notification->refresh()->read_at)->not->toBeNull();
});

test('mark all as read updates only own unread notifications in a single query', function (): void {
    $unread = collect(range(1, 3))->map(fn (): FluxErp\Models\Notification => createNotification($this->user));

    $alreadyRead = createNotification($this->user);
    $alreadyRead->forceFill(['read_at' => now()->subWeek()])->save();
    $readAt = $alreadyRead->refresh()->read_at;

    $foreign = createNotification(FluxErp\Models\User::factory()->create());

    $component = Livewire::actingAs($this->user)->test(Notifications::class);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $component->call('markAllAsRead')
        ->assertSet('unread', 0)
        ->assertDispatched('notifications-changed');

    $updates = collect(DB::getQueryLog())
        ->filter(
            fn (array $query): bool => str_starts_with(strtolower(data_get($query, 'query')), 'update `notifications`')
        );

    expect($updates)->toHaveCount(1)
        ->and($this->user->unreadNotifications()->count())->toBe(0)
        ->and($unread->every(
            fn (FluxErp\Models\Notification $notification): bool => ! is_null($notification->refresh()->read_at)
        ))->toBeTrue()
        ->and($alreadyRead->refresh()->read_at->equalTo($readAt))->toBeTrue()
        ->and($foreign->refresh()->read_at)->toBeNull();
});

function shownNotificationIds(Testable $component): array
{
    $component->call('showNotifications');

    return collect(data_get($component->effects, 'dispatches'))
        ->where('name', 'ts-ui:toast-list')
        ->map(fn (array $dispatch): ?string => data_get($dispatch, 'params.hooks.close.params'))
        ->values()
        ->all();
}

test('show notifications loads every unread notification once in pages of twenty', function (): void {
    $expected = collect(range(1, 65))
        ->map(function (int $minutes): string {
            $notification = createNotification($this->user);
            $notification->forceFill(['created_at' => now()->subMinutes($minutes)])->save();

            return $notification->getKey();
        });

    $component = Livewire::actingAs($this->user)->test(Notifications::class);

    $pages = collect(range(1, 4))
        ->map(fn (): array => shownNotificationIds($component));

    expect($pages->map(fn (array $page): int => count($page))->all())->toBe([20, 20, 20, 5])
        ->and($pages->flatten()->all())->toBe($expected->all());
});

test('closing a notification does not skip one on the next page', function (): void {
    $expected = collect(range(1, 25))
        ->map(function (int $minutes): string {
            $notification = createNotification($this->user);
            $notification->forceFill(['created_at' => now()->subMinutes($minutes)])->save();

            return $notification->getKey();
        });

    $component = Livewire::actingAs($this->user)->test(Notifications::class);

    expect(shownNotificationIds($component))->toBe($expected->take(20)->all());

    $component->call('markAsRead', $expected->first());

    expect(shownNotificationIds($component))->toBe($expected->slice(20)->values()->all());
});

test('notifications with the same timestamp are each loaded once', function (): void {
    $createdAt = now()->subHour();
    $expected = collect(range(1, 65))
        ->map(function () use ($createdAt): string {
            $notification = createNotification($this->user);
            $notification->forceFill(['created_at' => $createdAt])->save();

            return $notification->getKey();
        });

    $component = Livewire::actingAs($this->user)->test(Notifications::class);

    $shown = collect(range(1, 4))
        ->flatMap(fn (): array => shownNotificationIds($component));

    expect($shown->sort()->values()->all())->toBe($expected->sort()->values()->all());
});

test('show notifications stops at the end and restarts after closing the slide', function (): void {
    $notification = createNotification($this->user);

    $component = Livewire::actingAs($this->user)->test(Notifications::class);

    expect(shownNotificationIds($component))->toBe([$notification->getKey()])
        ->and(shownNotificationIds($component))->toBe([]);

    $component->call('closeNotifications');

    expect(shownNotificationIds($component))->toBe([$notification->getKey()]);
});

test('send notify ignores a notification of another user', function (): void {
    $notification = createNotification(
        FluxErp\Models\User::factory()->create(),
        ['title' => 'Foreign secret', 'accept' => ['url' => 'https://example.com/foreign']]
    );

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('sendNotify', [
            'id' => $notification->getKey(),
            'markAsRead' => true,
            'accept' => ['url' => 'https://example.com/attacker'],
        ])
        ->assertDontSee('Foreign secret');

    expect($notification->refresh()->read_at)->toBeNull();
});

test('send notify marks an own notification as read', function (): void {
    $notification = createNotification($this->user);

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('sendNotify', [
            'id' => $notification->getKey(),
            'markAsRead' => true,
            'accept' => ['url' => 'https://example.com/own'],
        ]);

    expect($notification->refresh()->read_at)->not->toBeNull();
});

test('send notifications shows a toast per entry and refreshes the unread count once', function (): void {
    $own = createNotification($this->user);
    $foreign = createNotification(FluxErp\Models\User::factory()->create());

    $notifications = collect(range(1, 48))
        ->map(fn (int $i): array => ['title' => 'Batch toast ' . $i])
        ->push(['id' => $own->getKey(), 'markAsRead' => true, 'title' => 'Batch toast own'])
        ->push(['id' => $foreign->getKey(), 'markAsRead' => true, 'title' => 'Batch toast foreign'])
        ->push('not a notification')
        ->all();

    $component = Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('sendNotifications', $notifications);

    $dispatches = collect(data_get($component->effects, 'dispatches'));

    expect($dispatches->where('name', 'ts-ui:toast')->count())->toBe(50)
        ->and($dispatches->where('name', 'notifications-changed')->count())->toBe(1)
        ->and($own->refresh()->read_at)->not->toBeNull()
        ->and($foreign->refresh()->read_at)->toBeNull();
});

test('send notifications handles at most one chunk per call', function (): void {
    $notifications = collect(range(1, Notifications::NOTIFY_CHUNK_SIZE + 10))
        ->map(fn (int $i): array => ['title' => 'Chunk toast ' . $i])
        ->all();

    $component = Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('sendNotifications', $notifications);

    expect(collect(data_get($component->effects, 'dispatches'))->where('name', 'ts-ui:toast')->count())
        ->toBe(Notifications::NOTIFY_CHUNK_SIZE);
});

test('shows the toast when the user is already on the accept url', function (): void {
    $url = url('/orders/280');

    app()->rebinding(
        'request',
        fn ($app, Request $request) => $request->headers->set('referer', $url)
    );

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('sendNotify', [
            'title' => 'Import finished',
            'description' => 'Order 280',
            'accept' => [
                'label' => 'Open',
                'url' => $url,
            ],
        ])
        ->assertDispatched(
            'ts-ui:toast',
            fn (string $event, array $params): bool => str_contains(data_get($params, 'title', ''), 'Import finished')
        );
});

test('notification toasts render title and description as safe html', function (): void {
    createNotification($this->user, [
        'title' => 'Task <img src="x" onerror="alert(1)"> & more is due soon',
        'description' => 'Line one<br onmouseover="alert(2)">Line <script>alert(3)</script>two',
    ]);

    $component = Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('showNotifications');

    $toast = collect(data_get($component->effects, 'dispatches'))
        ->firstWhere('name', 'ts-ui:toast-list');

    expect(data_get($toast, 'params.title'))
        ->toContain('Task &lt;img src=&quot;x&quot; onerror=&quot;alert(1)&quot;&gt; &amp; more is due soon')
        ->and(data_get($toast, 'params.description'))->toBe('Line one<br />Line two');
});

test('notification toasts keep the text of formatted descriptions', function (): void {
    createNotification($this->user, [
        'title' => 'Comment',
        'description' => '<p>Order <b>4711</b> is <strong>done</strong>, '
            . '<span class="mention" data-type="mention" data-id="1" data-label="Max">@Max</span></p>'
            . '<p>Second <a href="https://example.com">line</a><style>p { color: red; }</style><script>alert(1)</script></p>'
            . '<ul><li>one<ul><li>two</li></ul></li></ul><table><tr><td>A</td><td>B</td></tr></table>'
            . str_repeat('<br>', 10000) . 'end',
    ]);

    $component = Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('showNotifications');

    $toast = collect(data_get($component->effects, 'dispatches'))
        ->firstWhere('name', 'ts-ui:toast-list');

    expect(html_entity_decode(data_get($toast, 'params.description')))
        ->toBe('Order 4711 is done, @Max<br />Second line<br />one<br />two<br />A B<br />end');
});

test('accept notify without a notification id does nothing', function (): void {
    $notification = createNotification($this->user, ['accept' => ['url' => 'https://example.com/own']]);

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('acceptNotify', null)
        ->assertOk()
        ->assertNoRedirect();

    expect($notification->refresh()->read_at)->toBeNull();
});

test('mark as read without a notification id does nothing', function (): void {
    $notification = createNotification($this->user);

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('markAsRead', null)
        ->assertOk();

    expect($notification->refresh()->read_at)->toBeNull();
});

test('accept notify and mark as read without any argument do nothing', function (): void {
    $notification = createNotification($this->user, ['accept' => ['url' => 'https://example.com/own']]);

    Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('acceptNotify')
        ->call('markAsRead')
        ->assertOk()
        ->assertNoRedirect();

    expect($notification->refresh()->read_at)->toBeNull();
});

test('send notifications shows no toast when the user turned pop ups off', function (): void {
    $this->user->update(['notification_popups' => false]);
    $own = createNotification($this->user);

    $component = Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('sendNotifications', [
            ['title' => 'Bell only'],
            ['id' => $own->getKey(), 'markAsRead' => true, 'title' => 'Bell only own'],
        ]);

    $dispatches = collect(data_get($component->effects, 'dispatches'));

    expect($dispatches->where('name', 'ts-ui:toast')->count())->toBe(0)
        ->and($dispatches->where('name', 'notifications-changed')->count())->toBe(1)
        ->and($own->refresh()->read_at)->not->toBeNull();
});

test('send notifications follows the instance default when the user has no choice', function (): void {
    FluxErp\Settings\CoreSettings::fake(['notification_popups' => false]);
    $this->user->update(['notification_popups' => null]);

    $component = Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('sendNotifications', [['title' => 'Instance default']]);

    expect(collect(data_get($component->effects, 'dispatches'))->where('name', 'ts-ui:toast')->count())
        ->toBe(0);
});

test('the user choice overrides the instance default', function (): void {
    FluxErp\Settings\CoreSettings::fake(['notification_popups' => false]);
    $this->user->update(['notification_popups' => true]);

    $component = Livewire::actingAs($this->user)
        ->test(Notifications::class)
        ->call('sendNotifications', [['title' => 'User override']]);

    expect(collect(data_get($component->effects, 'dispatches'))->where('name', 'ts-ui:toast')->count())
        ->toBe(1);
});
