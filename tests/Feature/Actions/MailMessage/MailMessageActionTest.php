<?php

use FluxErp\Actions\MailFolder\CreateMailFolder;
use FluxErp\Actions\MailMessage\CreateMailMessage;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Jobs\AssignOrderToCommunicationJob;
use FluxErp\Models\Address;
use FluxErp\Models\Communication;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Laravel\Scout\EngineManager;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\CommunicationException;

beforeEach(function (): void {
    $this->mailAccount = MailAccount::factory()->create();
    $this->mailFolder = CreateMailFolder::make([
        'mail_account_id' => $this->mailAccount->getKey(),
        'name' => 'Inbox',
        'slug' => 'INBOX',
    ])->validate()->execute();
});

test('create mail message', function (): void {
    $message = CreateMailMessage::make([
        'mail_folder_id' => $this->mailFolder->getKey(),
        'mail_account_id' => $this->mailAccount->getKey(),
        'from' => 'test@example.com',
        'subject' => 'Test Email',
        'text_body' => 'Hello World',
        'communication_type_enum' => 'mail',
    ])->validate()->execute();

    expect($message)->subject->toBe('Test Email');
});

test('links the mail to the order found by its subject', function (): void {
    $order = createOrderForMailSearch();
    fakeMeilisearchResponse(orderSearchResponse($order));

    $message = createAutoAssignedMail($this->mailFolder);

    $this->assertDatabaseHas('communicatable', [
        'communication_id' => $message->getKey(),
        'communicatable_type' => $order->getMorphClass(),
        'communicatable_id' => $order->getKey(),
    ]);
    Queue::assertNotPushed(AssignOrderToCommunicationJob::class);
});

test('keeps the mail and searches the order later when the search does not answer', function (
    Throwable $failure
): void {
    Exceptions::fake();
    fakeMeilisearchResponse($failure);

    $message = createAutoAssignedMail($this->mailFolder);

    $this->assertDatabaseHas('communications', ['id' => $message->getKey(), 'subject' => 'Order 4711']);
    $this->assertDatabaseMissing('communicatable', ['communication_id' => $message->getKey()]);
    Exceptions::assertReportedCount(1);
    Queue::assertPushed(
        AssignOrderToCommunicationJob::class,
        fn (AssignOrderToCommunicationJob $job): bool => $job->communication->is($message)
            && $job->afterCommit === true
            && ! is_null($job->delay)
    );
})->with([
    'unreachable' => fn () => new ConnectException('refused', new Request('POST', 'search')),
    'timeout' => fn () => new NetworkTimeoutException('timed out', new Request('POST', 'search')),
    'timeout while answering' => fn () => new ResponseTimeoutException(
        'timed out',
        new Request('POST', 'search'),
        new Response()
    ),
    'connection lost while answering' => fn () => new ResponseTransferException(
        'connection reset',
        new Request('POST', 'search'),
        new Response()
    ),
]);

test('does not hide a rejected order search', function (): void {
    fakeMeilisearchResponse(new Response(
        400,
        ['Content-Type' => 'application/json'],
        json_encode(['message' => 'commission is not searchable', 'code' => 'invalid_search_attributes_to_search_on'])
    ));

    expect(fn () => createAutoAssignedMail($this->mailFolder))
        ->toThrow(ApiException::class, 'commission is not searchable');

    Queue::assertNotPushed(AssignOrderToCommunicationJob::class);
});

test('skips the order search without meilisearch', function (): void {
    Exceptions::fake();
    Queue::fake();
    $order = createOrderForMailSearch();

    $message = createAutoAssignedMail($this->mailFolder, $order->order_number);

    $this->assertDatabaseHas('communications', ['id' => $message->getKey(), 'subject' => $order->order_number]);
    $this->assertDatabaseMissing('communicatable', ['communication_id' => $message->getKey()]);
    Exceptions::assertNothingReported();
    Queue::assertNotPushed(AssignOrderToCommunicationJob::class);
});

test('the retry links the order once the search answers again', function (): void {
    Exceptions::fake();
    $order = createOrderForMailSearch();
    $unreachable = new ConnectException('refused', new Request('POST', 'search'));
    fakeMeilisearchResponse(
        $unreachable,
        $unreachable,
        orderSearchResponse($order),
        orderSearchResponse($order)
    );
    $message = createAutoAssignedMail($this->mailFolder);
    $job = Queue::pushed(AssignOrderToCommunicationJob::class)->sole();

    expect(fn () => $job->handle())->toThrow(CommunicationException::class);
    $this->assertDatabaseMissing('communicatable', ['communication_id' => $message->getKey()]);

    $job->handle();
    $job->handle();

    expect($order->communications()->pluck('communications.id')->all())->toBe([$message->getKey()]);
});

test('links no order to a mail without a subject', function (): void {
    fakeMeilisearchResponse(orderSearchResponse(createOrderForMailSearch()));

    $message = createAutoAssignedMail($this->mailFolder, null);

    $this->assertDatabaseHas('communications', ['id' => $message->getKey(), 'subject' => null]);
    $this->assertDatabaseMissing('communicatable', ['communication_id' => $message->getKey()]);
});

function createAutoAssignedMail(MailFolder $mailFolder, ?string $subject = 'Order 4711'): Communication
{
    $mailFolder->mailAccount->update(['has_auto_assign' => true]);

    return CreateMailMessage::make([
        'mail_folder_id' => $mailFolder->getKey(),
        'mail_account_id' => $mailFolder->mail_account_id,
        'from' => 'test@example.com',
        'subject' => $subject,
        'text_body' => 'Hello World',
        'communication_type_enum' => 'mail',
    ])
        ->validate()
        ->execute();
}

function createOrderForMailSearch(): Order
{
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);

    return Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order])
            ->getKey(),
        'payment_type_id' => PaymentType::factory()->create()->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => Tenant::default()->getKey(),
    ]);
}

function fakeMeilisearchResponse(Response|Throwable ...$responses): void
{
    Queue::fake();
    config(['scout.driver' => 'meilisearch']);
    app(EngineManager::class)->forgetDrivers();
    app()->instance(MeilisearchClient::class, new MeilisearchClient(
        'http://meilisearch.test',
        httpClient: new HttpClient(['handler' => HandlerStack::create(new MockHandler($responses))])
    ));
}

function orderSearchResponse(Order $order): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'hits' => [['id' => $order->getKey()]],
        'query' => 'Order 4711',
        'processingTimeMs' => 1,
        'limit' => 1,
        'offset' => 0,
        'estimatedTotalHits' => 1,
    ]));
}
