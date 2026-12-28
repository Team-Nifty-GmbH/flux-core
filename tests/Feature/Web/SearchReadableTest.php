<?php

use FluxErp\Models\Calendar;
use FluxErp\Models\CalendarEvent;
use FluxErp\Models\Communication;
use FluxErp\Models\Contact;
use FluxErp\Models\DeviceToken;
use FluxErp\Models\MailAccount;
use FluxErp\Models\Media;
use FluxErp\Models\Notification;
use FluxErp\Models\Permission;
use FluxErp\Models\PushSubscription;
use FluxErp\Models\Role;
use FluxErp\Models\Token;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\NullEngine;

beforeEach(function (): void {
    $accounts = MailAccount::factory()->count(2)->create();
    $this->user->mailAccounts()->attach($accounts[0]);

    [$this->ownMail, $this->otherMail, $this->call] = collect([
        ['mail', $accounts[0]->getKey()],
        ['mail', $accounts[1]->getKey()],
        ['phone-call', null],
    ])
        ->map(fn (array $row): Communication => Communication::factory()->create([
            'communication_type_enum' => $row[0],
            'mail_account_id' => $row[1],
            'subject' => 'Quarterly numbers',
        ]))
        ->all();

    $this->ids = [$this->ownMail->getKey(), $this->otherMail->getKey(), $this->call->getKey()];

    $this->search = fn (string $model, array $parameters): TestResponse => $this
        ->actingAs($this->user, 'web')
        ->postJson(route('search', ['model' => $model]), $parameters);
});

test('the search returns readable communications only', function (array $parameters): void {
    if (array_key_exists('selected', $parameters)) {
        $parameters['selected'] = $this->ids;
    }

    $ids = ($this->search)('communication', array_merge(['searchFields' => ['subject']], $parameters))
        ->assertOk()
        ->json('*.id');

    expect($ids)->toEqualCanonicalizing([$this->ownMail->getKey(), $this->call->getKey()]);
})->with([
    'search' => [['search' => 'Quarterly']],
    'open list' => [[]],
    'or condition' => [['where' => [['id', '=', 0]], 'whereIn' => [['subject', ['Quarterly numbers'], 'or']]]],
    'selected' => [['selected' => []]],
    'selected missing the conditions' => [['selected' => [], 'where' => [['subject', '=', 'nope']]]],
]);

test('a related communication is matched and returned only when it is readable', function (): void {
    $contacts = Contact::factory()->count(2)->create();
    $contacts[0]->communications()->attach([$this->ownMail->getKey(), $this->otherMail->getKey()]);
    $contacts[1]->communications()->attach($this->otherMail->getKey());
    $where = ['whereIn' => [['id', $contacts->modelKeys()]]];

    $contact = ($this->search)('contact', $where + [
        'searchFields' => ['communications.subject'],
        'search' => 'Quarterly',
        'with' => ['communications'],
        'fields' => ['communications'],
    ])
        ->assertOk()
        ->assertJsonCount(1)
        ->json('0');

    expect($contact['id'])->toBe($contacts[0]->getKey())
        ->and(array_column($contact['communications'], 'id'))->toBe([$this->ownMail->getKey()]);

    ($this->search)('contact', $where + ['searchFields' => ['id'], 'whereHas' => ['communications']])
        ->assertOk()
        ->assertJsonCount(1);
});

test('the search returns events of readable calendars only', function (): void {
    $calendars = Calendar::factory()->count(3)->create(['is_public' => false]);
    $calendars[1]->update(['is_public' => true]);
    $this->user->calendars()->attach($calendars[0], ['permission' => 'reader']);
    $events = $calendars->map(fn (Calendar $calendar): CalendarEvent => CalendarEvent::factory()->create([
        'calendar_id' => $calendar->getKey(),
        'title' => 'Appraisal',
    ]));

    $ids = ($this->search)('calendar_event', ['searchFields' => ['title'], 'search' => 'Appraisal'])
        ->assertOk()
        ->json('*.id');

    expect($ids)->toEqualCanonicalizing([$events[0]->getKey(), $events[1]->getKey()]);
});

test('the change log of mails and excluded models is not searchable', function (): void {
    $contact = Contact::factory()->create();

    $subjects = [
        $this->otherMail,
        app(Notification::class)->forceFill(['id' => 1]),
        app(Media::class)->forceFill(['id' => 1]),
        $contact,
    ];

    foreach ($subjects as $subject) {
        activity()->performedOn($subject)->event('mailtest')->log('mailtest');
    }

    activity()->event('mailtest')->log('mailtest');

    $subjects = ($this->search)('activity', ['searchFields' => ['event'], 'search' => 'mailtest'])
        ->assertOk()
        ->json('*.subject_type');

    expect($subjects)->toEqualCanonicalizing([$contact->getMorphClass(), null]);
});

test('files are not listed by the search', function (): void {
    Media::factory()->create([
        'model_type' => $this->otherMail->getMorphClass(),
        'model_id' => $this->otherMail->getKey(),
        'name' => 'mailtest',
    ]);

    ($this->search)('media', ['searchFields' => ['name'], 'search' => 'mailtest'])
        ->assertOk()
        ->assertExactJson([]);
});

test('notifications and device data are not searchable', function (string $class): void {
    ($this->search)(str_replace('\\', '/', $class), ['searchFields' => ['id']])->assertForbidden();
})->with([Notification::class, DeviceToken::class, PushSubscription::class]);

test('a super admin finds every communication', function (): void {
    $this->user->assignRole(Role::findOrCreate('Super Admin', 'web'));

    ($this->search)('communication', ['searchFields' => ['subject'], 'search' => 'Quarterly'])
        ->assertOk()
        ->assertJsonCount(3);
});

test('communications outside of the search stay as they are', function (): void {
    ($this->search)('communication', ['searchFields' => ['subject']])->assertOk();
    $this->app->instance('request', Request::create('/'));

    expect(Communication::query()->whereKey($this->ids)->count())->toBe(3);
});

test('the full text search returns readable communications only', function (): void {
    $hits = array_map(fn (int $id): array => ['id' => $id], $this->ids);
    resolve(EngineManager::class)->extend('hits', fn (): NullEngine => new class($hits) extends NullEngine
    {
        public function __construct(protected array $hits) {}

        public function search(Builder $builder): array
        {
            return ['hits' => $this->hits];
        }
    });
    config(['scout.driver' => 'hits']);

    $ids = ($this->search)('communication', ['search' => 'Quarterly'])
        ->assertOk()
        ->json('*.id');

    expect($ids)->toEqualCanonicalizing([$this->ownMail->getKey(), $this->call->getKey()]);
});

test('a token keeps reading what its permissions allow', function (): void {
    $token = Token::query()->create(['name' => 'integration']);
    $token->givePermissionTo(
        Permission::findOrCreate('api.search.{model}.get', 'token'),
        Permission::findOrCreate('model.communication.get', 'token')
    );

    Auth::forgetGuards();

    $this->withToken($token->createToken('integration')->plainTextToken)
        ->getJson('/api/search/communication?searchFields[]=subject&search=Quarterly')
        ->assertOk()
        ->assertJsonCount(3);
});
