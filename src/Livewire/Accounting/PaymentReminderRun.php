<?php

namespace FluxErp\Livewire\Accounting;

use Carbon\Carbon;
use FluxErp\Actions\PaymentReminder\BundlePaymentReminders;
use FluxErp\Actions\PaymentReminder\CreatePaymentReminder;
use FluxErp\Contracts\OffersPrinting;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentReminder;
use FluxErp\Traits\Livewire\Actions;
use FluxErp\Traits\Livewire\CreatesDocuments;
use FluxErp\View\Printing\PaymentReminder\PaymentReminderView;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\SerializableClosure\SerializableClosure;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Throwable;

class PaymentReminderRun extends Component
{
    use Actions, CreatesDocuments;

    #[Locked]
    public array $groups = [];

    /** Selected order ids (selection is per invoice). */
    public array $selectedOrders = [];

    /** Editable recipient email per group, keyed by group key. */
    public array $recipientEmails = [];

    /**
     * Orders whose reminders were dispatched in this session. The sends run as a
     * queued batch, so the database still lists them as due when the component
     * reloads; hide them optimistically instead of forcing a manual reload.
     */
    #[Locked]
    public array $sentOrderIds = [];

    public ?string $filterLevel = null;

    public ?string $search = null;

    public ?int $minOverdueDays = null;

    public string $sort = 'overdue_days_desc';

    #[Locked]
    public ?string $previewSrc = null;

    public bool $showPreview = false;

    /**
     * The invoice currently being mailed one by one. Editing the mail text before
     * it goes out only works for a single reminder, never for the bulk run, so the
     * mail dialog always operates on exactly this order.
     */
    #[Locked]
    public ?int $documentOrderId = null;

    #[Locked]
    public int $page = 1;

    #[Locked]
    public ?int $perPage = null;

    #[Locked]
    public array $totals = [
        'groups' => 0,
        'orders' => 0,
        'balance' => '0',
    ];

    #[Locked]
    public array $deselectedOrderIds = [];

    #[Locked]
    public array $editedRecipientEmails = [];

    public function mount(): void
    {
        $this->perPage ??= 50;

        $this->loadData();
    }

    public function render(): View
    {
        return view('flux::livewire.accounting.payment-reminder-run');
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['filterLevel', 'search', 'minOverdueDays', 'sort'], true)) {
            $this->page = 1;
            $this->loadData();
        }
    }

    #[Computed]
    public function isEmpty(): bool
    {
        return blank($this->groups);
    }

    #[Computed]
    public function lastPage(): int
    {
        return $this->perPage
            ? max(1, (int) ceil((data_get($this->totals, 'groups') ?? 0) / $this->perPage))
            : 1;
    }

    public function gotoPage(int $page): void
    {
        $this->page = $page;
        $this->loadData();
    }

    public function loadData(): void
    {
        $this->rememberPageChanges();

        $today = Carbon::today();

        $orders = resolve_static(Order::class, 'query')
            ->wherePaymentReminderDue()
            ->when(
                $this->sentOrderIds,
                fn (Builder $query, array $sentOrderIds) => $query->whereKeyNot($sentOrderIds)
            )
            ->when(
                filled($this->filterLevel),
                fn (Builder $query) => $query->where(
                    'payment_reminder_current_level',
                    (int) $this->filterLevel - 1
                )
            )
            ->when(
                $this->minOverdueDays > 0,
                fn (Builder $query) => $query->whereDate(
                    'payment_reminder_next_date',
                    '<=',
                    $today->copy()->subDays($this->minOverdueDays)->toDateString()
                )
            )
            ->when(
                filled($this->search),
                fn (Builder $query) => $query->where(
                    fn (Builder $query) => $query
                        ->where('invoice_number', 'like', '%' . $this->search . '%')
                        ->orWhereHas(
                            'contact',
                            fn (Builder $query) => $query
                                ->where('customer_number', 'like', '%' . $this->search . '%')
                        )
                        ->orWhereHas(
                            'contact.addresses',
                            fn (Builder $query) => $query
                                ->where('company', 'like', '%' . $this->search . '%')
                                ->orWhere('name', 'like', '%' . $this->search . '%')
                                ->orWhere('firstname', 'like', '%' . $this->search . '%')
                                ->orWhere('lastname', 'like', '%' . $this->search . '%')
                        )
                )
            )
            ->with(['contact:id,invoice_address_id,main_address_id,customer_number', 'addressInvoice'])
            ->get();

        $groups = $orders
            ->groupBy(fn (Order $order): string => implode('-', [
                $order->contact_id,
                (int) $order->payment_reminder_current_level + 1,
                (int) $order->resolveMailablePaymentReminderAddress()?->getKey(),
            ]))
            ->map(function (Collection $group, string $key) use ($today): array {
                $order = $group->first();
                $address = $order->resolveMailablePaymentReminderAddress();

                $orders = $group
                    ->map(fn (Order $order) => [
                        'id' => $order->getKey(),
                        'invoice_number' => $order->invoice_number,
                        'invoice_date' => $order->invoice_date?->isoFormat('L'),
                        'balance' => $order->balance,
                        'next_date' => $order->payment_reminder_next_date?->isoFormat('L'),
                        'overdue_days' => $order->payment_reminder_next_date
                            ? (int) abs($order->payment_reminder_next_date->startOfDay()->diffInDays($today))
                            : 0,
                    ])
                    ->values()
                    ->all();

                return [
                    'key' => $key,
                    'contact_id' => $order->contact_id,
                    'contact_name' => $address?->getLabel() ?? $order->contact?->customer_number,
                    'recipient_email' => $address?->email_primary,
                    'next_level' => (int) $order->payment_reminder_current_level + 1,
                    'order_count' => $group->count(),
                    'total_balance' => $group->sum('balance'),
                    'max_overdue_days' => collect($orders)->max('overdue_days') ?? 0,
                    'orders' => $orders,
                ];
            })
            ->values();

        $this->totals = [
            'groups' => $groups->count(),
            'orders' => $orders->count(),
            'balance' => $orders->reduce(
                fn (string $carry, Order $order): string => bcadd($carry, $order->balance, 9),
                '0'
            ),
        ];
        unset($this->lastPage);
        $this->page = min(max($this->page, 1), $this->lastPage);

        $this->groups = $this->sortGroups($groups->sortBy('key'))
            ->when($this->perPage, fn (Collection $groups) => $groups->forPage($this->page, $this->perPage))
            ->values()
            ->all();

        // Default to everything on the page selected so the user only has to deselect.
        // Ids are kept as strings to match the checkbox `value` attributes.
        $this->selectedOrders = collect($this->visibleOrderIds())
            ->diff($this->deselectedOrderIds)
            ->map(fn (int $id) => (string) $id)
            ->values()
            ->all();

        // Prefill the editable recipient with the resolved address; stays overridable.
        $this->recipientEmails = collect($this->groups)
            ->mapWithKeys(fn (array $group) => [
                $group['key'] => data_get($this->editedRecipientEmails, $group['key']) ?? $group['recipient_email'],
            ])
            ->all();
    }

    public function preview(int $orderId): void
    {
        $order = resolve_static(Order::class, 'query')
            ->whereKey($orderId)
            ->with(['orderType', 'contact'])
            ->first();

        if (! $order) {
            return;
        }

        $reminder = app(PaymentReminder::class);
        $reminder->order_id = $order->getKey();
        $reminder->reminder_level = (int) $order->payment_reminder_current_level + 1;
        $reminder->setRelation('order', $order);

        try {
            $view = PaymentReminderView::make($reminder)
                ->preview()
                ->print();

            $this->previewSrc = 'data:application/pdf;base64,' . base64_encode($view->pdf->output());
            $this->showPreview = true;
        } catch (Throwable $e) {
            exception_to_notifications($e, $this);
        }
    }

    /**
     * Opens the mail dialog for one invoice so the user can adjust the text before
     * sending. Deliberately single invoice only: the bulk run sends one mail per
     * invoice without user interaction, which leaves nothing to edit.
     */
    #[Renderless]
    public function editMail(int $orderId): void
    {
        try {
            resolve_static(CreatePaymentReminder::class, 'canPerformAction', [true]);
        } catch (UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return;
        }

        $this->documentOrderId = $orderId;

        $this->openCreateDocumentsModal();
    }

    public function createDocuments(): void
    {
        $order = resolve_static(Order::class, 'query')
            ->whereKey($this->documentOrderId)
            ->wherePaymentReminderEligible()
            ->first();

        if (! $order) {
            $this->toast()
                ->warning(__('This order can no longer be reminded.'))
                ->send();

            return;
        }

        $listedLevel = $this->listedLevel($order->getKey());

        if (is_null($listedLevel) || ! $order->isPaymentReminderDue($listedLevel)) {
            $this->notifyListChanged([$order->getKey()]);
            $this->loadData();

            return;
        }

        try {
            $reminder = CreatePaymentReminder::make([
                'order_id' => $order->getKey(),
                'reminder_level' => (int) $order->payment_reminder_current_level + 1,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return;
        }

        $this->createDocumentFromItems($reminder);

        $this->markAsSent([$order->getKey()]);
        $this->loadData();
    }

    public function sendGroup(string $key, ?array $confirmedOrderIds = null): void
    {
        $group = collect($this->groups)->firstWhere('key', $key);
        $groupIds = array_column(data_get($group, 'orders') ?? [], 'id');
        $orderIds = is_null($confirmedOrderIds)
            ? (array_values(array_intersect($groupIds, $this->selectedOrders)) ?: $groupIds)
            : array_values(array_intersect($groupIds, $confirmedOrderIds));

        if (! $orderIds) {
            $this->notifyListChanged($confirmedOrderIds ?? []);

            return;
        }

        $this->handleSendResult($this->sendBundle($orderIds), $orderIds);

        $this->loadData();
    }

    public function sendSelected(?array $confirmedOrderIds = null): void
    {
        $orderIds = array_values(array_intersect(
            $this->visibleOrderIds(),
            $this->selectedOrders,
            $confirmedOrderIds ?? $this->selectedOrders
        ));

        if (! $orderIds) {
            $this->notifyListChanged($confirmedOrderIds ?? []);

            return;
        }

        $this->handleSendResult($this->sendBundle($orderIds), $orderIds);

        $this->loadData();
    }

    protected function getAttachments(OffersPrinting $item): array
    {
        $invoice = $item->order->invoice();

        return $invoice
            ? [
                'id' => $invoice->getKey(),
                'name' => $invoice->file_name,
            ]
            : [];
    }

    protected function getBladeParameters(OffersPrinting $item): array|SerializableClosure|null
    {
        $reminderId = $item->getKey();

        return new SerializableClosure(
            fn (): array => [
                'paymentReminder' => resolve_static(PaymentReminder::class, 'query')
                    ->whereKey($reminderId)
                    ->first(),
            ]
        );
    }

    protected function getCommunicatableId(OffersPrinting $item): int
    {
        return $item->order_id;
    }

    protected function getCommunicatableType(OffersPrinting $item): string
    {
        return morph_alias(Order::class);
    }

    protected function getDefaultTemplateId(OffersPrinting $item): ?int
    {
        return $item->getPaymentReminderText()?->email_template_id;
    }

    protected function getPreferredLanguageId(OffersPrinting $item): ?int
    {
        return $item->order->language_id;
    }

    protected function getPrintLayouts(): array
    {
        return app(PaymentReminder::class)->resolvePrintViews();
    }

    protected function getSubject(OffersPrinting $item, array $documents): ?string
    {
        return $item->getPaymentReminderText()?->reminder_subject
            ?? __('Reminder Level') . ' ' . $item->reminder_level;
    }

    /** The group recipient stays editable, so it wins over the resolved address. */
    protected function getTo(OffersPrinting $item, array $documents): array
    {
        $groupKey = data_get($this->listedGroup($item->order_id), 'key') ?? '';
        $email = (data_get($this->recipientEmails, $groupKey) ?? data_get($this->editedRecipientEmails, $groupKey))
            ?: $item->order->resolveMailablePaymentReminderAddress()?->email_primary;

        return array_filter(Arr::wrap($email));
    }

    /**
     * Only the invoices that actually made it into the send batch may disappear from
     * the run. The rest stay listed together with the reason they were held back, so
     * a misconfigured reminder level can no longer look like a completed run.
     */
    protected function handleSendResult(?array $result, array $orderIds): void
    {
        if (is_null($result)) {
            return;
        }

        $unsendable = data_get($result, 'unsendable') ?? [];
        $unsendableIds = array_column($unsendable, 'id');

        $this->markAsSent(array_values(array_diff(array_map('intval', $orderIds), $unsendableIds)));

        if (! $unsendable) {
            return;
        }

        $this->selectedOrders = array_values(array_diff(
            $this->selectedOrders,
            collect($unsendable)
                ->filter(fn (array $entry): bool => $entry['reminder_level'] !== $this->listedLevel($entry['id']))
                ->map(fn (array $entry): string => (string) $entry['id'])
                ->all()
        ));

        $this->toast()
            ->warning(
                __(':count of :total reminders were not sent', [
                    'count' => count($unsendable),
                    'total' => count($orderIds),
                ]),
                collect($unsendable)
                    ->groupBy('reason')
                    ->map(fn (Collection $entries, string $reason) => $reason . ' ('
                        . trans_choice('{1} :count invoice|[2,*] :count invoices', $entries->count())
                        . ')'
                    )
                    ->implode(' ')
            )
            ->persistent()
            ->send();
    }

    protected function listedGroup(int $orderId): ?array
    {
        return collect($this->groups)->first(
            fn (array $group): bool => in_array($orderId, array_column($group['orders'], 'id'), true)
        );
    }

    protected function listedLevel(int $orderId): ?int
    {
        return data_get($this->listedGroup($orderId), 'next_level');
    }

    protected function markAsSent(array $orderIds): void
    {
        $this->sentOrderIds = array_values(array_unique(array_merge(
            $this->sentOrderIds,
            array_map('intval', $orderIds)
        )));

        $this->selectedOrders = array_values(array_diff(
            $this->selectedOrders,
            array_map('strval', $orderIds)
        ));
    }

    protected function notifyListChanged(array $orderIds): void
    {
        if (! $orderIds || array_intersect($orderIds, $this->sentOrderIds)) {
            return;
        }

        $this->toast()
            ->warning(__('The list has changed in the meantime. No reminders were sent.'))
            ->send();
    }

    protected function rememberPageChanges(): void
    {
        $visibleOrderIds = $this->visibleOrderIds();

        $this->deselectedOrderIds = array_values(array_merge(
            array_diff($this->deselectedOrderIds, $visibleOrderIds),
            array_diff($visibleOrderIds, $this->selectedOrders, $this->sentOrderIds)
        ));

        foreach ($this->groups as $group) {
            $email = data_get($this->recipientEmails, $group['key']);
            $loadedEmail = data_get($this->editedRecipientEmails, $group['key']) ?? $group['recipient_email'];

            if (blank($email)) {
                unset($this->editedRecipientEmails[$group['key']]);
            } elseif ($email !== $loadedEmail) {
                $this->editedRecipientEmails[$group['key']] = $email;
            }
        }
    }

    protected function sendBundle(array $orderIds): ?array
    {
        if (! $orderIds) {
            return null;
        }

        $orderIds = array_map('intval', $orderIds);

        // Pair every order with its group's editable recipient so validation
        // ties the recipient to its invoice instead of a separate keyed map.
        $orders = [];

        foreach ($this->groups as $group) {
            $email = data_get($this->recipientEmails, $group['key']);

            foreach ($group['orders'] as $order) {
                if (in_array($order['id'], $orderIds, true)) {
                    $orders[] = [
                        'id' => $order['id'],
                        'recipient' => filled($email) ? $email : null,
                        'reminder_level' => $group['next_level'],
                    ];
                }
            }
        }

        try {
            // Fans the sends out as a monitored batch; the batch progress toast
            // reports the deliveries, so only the held-back invoices are toasted here.
            return BundlePaymentReminders::make(['orders' => $orders])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return null;
        }
    }

    protected function sortGroups(Collection $groups): Collection
    {
        return match ($this->sort) {
            'overdue_days_asc' => $groups->sortBy('max_overdue_days')->values(),
            'balance_desc' => $groups->sortByDesc(fn (array $group) => (float) $group['total_balance'])->values(),
            'balance_asc' => $groups->sortBy(fn (array $group) => (float) $group['total_balance'])->values(),
            'contact_asc' => $groups->sortBy('contact_name')->values(),
            'contact_desc' => $groups->sortByDesc('contact_name')->values(),
            default => $groups->sortByDesc('max_overdue_days')->values(),
        };
    }

    protected function visibleOrderIds(): array
    {
        return array_column(array_merge(...array_column($this->groups, 'orders')), 'id');
    }
}
