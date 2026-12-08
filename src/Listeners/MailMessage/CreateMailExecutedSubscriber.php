<?php

namespace FluxErp\Listeners\MailMessage;

use FluxErp\Actions\Comment\CreateComment;
use FluxErp\Actions\Lead\CreateLead;
use FluxErp\Actions\MailMessage\CreateMailMessage;
use FluxErp\Actions\MailMessage\SendMail;
use FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice;
use FluxErp\Actions\Ticket\CreateTicket;
use FluxErp\Models\Address;
use FluxErp\Models\Comment;
use FluxErp\Models\Communication;
use FluxErp\Models\Currency;
use FluxErp\Models\EventSubscription;
use FluxErp\Models\Lead;
use FluxErp\Models\Media;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\Tenant;
use FluxErp\Models\Ticket;
use FluxErp\Models\User;
use FluxErp\Settings\TicketSettings;
use FluxErp\Support\Html\RichTextSanitizer;
use FluxErp\View\Printing\Communication\CommunicationView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Support\CauserResolver;
use Throwable;

class CreateMailExecutedSubscriber
{
    protected ?Address $address = null;

    public function createLead(Communication $communication): ?Lead
    {
        if (! $this->address) {
            return null;
        }

        try {
            /** @var Lead $lead */
            $lead = CreateLead::make([
                'address_id' => $this->address->getKey(),
                'name' => $communication->subject,
                'description' => $communication->text_body ?: resolve_static(
                    RichTextSanitizer::class,
                    'sanitize',
                    ['html' => $communication->html_body]
                ),
            ])
                ->validate()
                ->execute();
        } catch (ValidationException) {
            return null;
        }

        $lead->communications()->attach($communication->getKey());

        foreach ($communication->getMedia('attachments') as $attachment) {
            try {
                /** @var Media $attachment */
                $attachment->copy($lead);
            } catch (Throwable) {
            }
        }

        return $lead;
    }

    public function createPurchaseInvoice(Communication $message, ?iterable $files = null): ?Collection
    {
        // Mails from one of our own domains never originate from a supplier, they
        // belong to the tenant owning that domain.
        $tenant = $this->findTenantByDomain($message->from);
        $contact = $tenant ? null : $this->address?->contact;
        $tenantId = $tenant?->getKey()
            ?? $message->mailAccount?->tenant?->getKey()
            ?? $contact?->getTenantId()
            ?? resolve_static(Tenant::class, 'default')?->getKey();

        $created = [];
        foreach ($files ?? $message->getMedia('attachments') as $attachment) {
            if (! $this->isInvoiceFile($attachment)) {
                continue;
            }

            try {
                $purchaseInvoice = CreatePurchaseInvoice::make([
                    'tenant_id' => $tenantId,
                    'contact_id' => $contact?->id,
                    'currency_id' => $contact?->currency_id ?? resolve_static(Currency::class, 'default')
                        ->getKey(),
                    'payment_type_id' => $contact?->purchase_payment_type_id ?? $contact?->payment_type_id,
                    'invoice_date' => $message->date->toDateString(),
                    'media' => [
                        'id' => $attachment->id,
                    ],
                ])
                    ->when(
                        $this->address,
                        fn (CreatePurchaseInvoice $action) => $action->actingAs($this->address)
                    )
                    ->validate()
                    ->execute();
            } catch (Throwable) {
                continue;
            }

            $created[] = $purchaseInvoice->getKey();
            $purchaseInvoice->communications()->attach($message->getKey());
        }

        return $created
            ? resolve_static(PurchaseInvoice::class, 'query')
                ->whereKey($created)
                ->get()
            : null;
    }

    // For a mail that carries its invoice in the text only, e.g. a payment receipt sent
    // through Stripe: the mail is printed to a PDF, which becomes the purchase invoice file.
    public function createPurchaseInvoiceFromBody(Communication $message): ?Collection
    {
        if ((blank(strip_tags($message->html_body ?? '')) && blank($message->text_body))
            || $message->getMedia('attachments')->contains(
                fn (Media $attachment): bool => $this->isInvoiceFile($attachment)
                    && (
                        in_array(
                            $attachment->mime_type,
                            app(PurchaseInvoice::class)->getMediaCollection('purchase_invoice')->acceptsMimeTypes,
                            true
                        )
                        || in_array(Str::lower($attachment->extension), ['pdf', 'xml', 'jpg', 'jpeg', 'png'], true)
                    )
            )
            // Every print of the mail hashes differently, so the duplicate check of the
            // purchase invoice file would not catch a second call for the same mail.
            || resolve_static(PurchaseInvoice::class, 'query')
                ->whereHas('communications', fn (Builder $query) => $query->whereKey($message->getKey()))
                ->exists()
        ) {
            return null;
        }

        try {
            $file = CommunicationView::make($message)->print()->attachToModel();
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        try {
            return $file ? $this->createPurchaseInvoice($message, [$file]) : null;
        } finally {
            // The purchase invoice keeps its own copy of the PDF.
            $file?->delete();
        }
    }

    public function createTicket(Communication $communication): ?Ticket
    {
        if (! $this->address) {
            return null;
        }

        try {
            /** @var Ticket $ticket */
            $ticket = CreateTicket::make([
                'tenant_id' => $this->address->getTenantId()
                    ?? resolve_static(Tenant::class, 'default')->getKey(),
                'authenticatable_type' => morph_alias(Address::class),
                'authenticatable_id' => $this->address->getKey(),
                'title' => $communication->subject,
                'description' => array_find(
                    [
                        $communication->text_body,
                        resolve_static(
                            RichTextSanitizer::class,
                            'sanitize',
                            ['html' => $communication->html_body]
                        ),
                    ],
                    fn (?string $body): bool => mb_strlen(trim($body ?? '')) >= 12
                ) ?? $communication->subject,
            ])
                ->actingAs($this->address)
                ->validate()
                ->execute();
        } catch (ValidationException $e) {
            Log::warning('Ticket could not be created from mail', [
                'communication_id' => $communication->getKey(),
                'errors' => $e->errors(),
            ]);

            return null;
        }

        $ticket->communications()->attach($communication->getKey());

        foreach ($communication->getMedia('attachments') as $attachment) {
            try {
                /** @var Media $attachment */
                $attachment->copy($ticket);
            } catch (Throwable) {
            }
        }

        if ($templateId = app(TicketSettings::class)->auto_reply_email_template_id) {
            try {
                SendMail::make([
                    'template_id' => $templateId,
                    'to' => [Str::between($communication->from, '<', '>') ?: $communication->from],
                    'blade_parameters' => [
                        'ticket' => $ticket,
                    ],
                    'communicatables' => [
                        [
                            'model_type' => $ticket->getMorphClass(),
                            'model_id' => $ticket->getKey(),
                        ],
                    ],
                ])
                    ->validate()
                    ->execute();
            } catch (Throwable $e) {
                $activity = activity()
                    ->event('ticket_auto_reply_failed')
                    ->performedOn($ticket);

                if ($e instanceof ValidationException) {
                    $activity->withProperties([
                        'errors' => $e->errors(),
                        'template_id' => $templateId,
                    ]);
                } else {
                    $activity->withProperties([
                        'error' => $e->getMessage(),
                        'template_id' => $templateId,
                    ]);
                }

                $activity->log(class_basename($e));
            }
        }

        return $ticket;
    }

    public function findAddress(Communication $communication): static
    {
        $this->address = resolve_static(
            Address::class,
            'findAddressByEmail',
            ['email' => Str::between($communication->from, '<', '>')]
        );

        if ($this->address) {
            app(CauserResolver::class)->setCauser($this->address);
        }

        return $this;
    }

    public function handle(CreateMailMessage $event): void
    {
        $message = $event->getResult();
        $this->findAddress($message);

        if ($message->mailFolder->can_create_purchase_invoice && $message->media()->count() !== 0) {
            $this->createPurchaseInvoice($message);
        }

        if ($message->mailFolder->can_create_lead) {
            $this->createLead($message);
        }

        $matches = [];
        preg_match(
            '/\[flux:comment:(\w+):(\d+)]/',
            $message->text_body . $message->html_body . $message->subject,
            $matches
        );
        $commenter = count($matches) === 3 && $message->mailFolder->can_create_ticket
            ? $this->findCommenter($message, $matches[1], $matches[2])
            : null;

        if ($commenter) {
            $textBody = $this->stripQuotedReply($message->text_body);
            $htmlBody = $this->stripQuotedReply($message->html_body);

            app(CauserResolver::class)->setCauser($commenter);

            try {
                $comment = CreateComment::make([
                    'model_type' => $matches[1],
                    'model_id' => $matches[2],
                    'comment' => nl2br(e(html_entity_decode($textBody ?? '')))
                        ?: trim(
                            resolve_static(RichTextSanitizer::class, 'sanitize', ['html' => $htmlBody]) ?? ''
                        )
                        ?: e($message->subject),
                    'is_internal' => $commenter instanceof User,
                ])
                    ->actingAs($commenter)
                    ->validate()
                    ->execute();

                $comment->model->communications()->attach($message->getKey());
            } catch (Throwable) {
            }
        } elseif ($message->mailFolder->can_create_ticket) {
            $this->createTicket($message);
        }
    }

    public function subscribe(): array
    {
        return [
            'action.executed: ' . resolve_static(CreateMailMessage::class, 'class') => 'handle',
        ];
    }

    protected function findCommenter(Communication $message, string $modelType, string $modelId): Address|User|null
    {
        $email = $message->from_mail;

        if (blank($email)) {
            return null;
        }

        return resolve_static(EventSubscription::class, 'query')
            ->where('channel', $modelType . '.' . $modelId)
            ->whereIn('event', ['eloquent.created: ' . resolve_static(Comment::class, 'class'), '*'])
            ->whereHasMorph(
                'subscribable',
                [resolve_static(Address::class, 'class'), resolve_static(User::class, 'class')],
                fn (Builder $query, string $type) => $query
                    ->where('is_active', true)
                    ->where(fn (Builder $query) => $query
                        ->where('email', $email)
                        ->when(
                            is_a($type, Address::class, true),
                            fn (Builder $query) => $query->orWhere('email_primary', $email)
                        )
                    )
            )
            ->with('subscribable')
            ->orderBy('subscribable_type')
            ->first()
            ?->subscribable;
    }

    protected function findTenantByDomain(?string $from): ?Tenant
    {
        $domain = $this->normalizeDomain(Str::between($from ?? '', '<', '>'));

        if (blank($domain)) {
            return null;
        }

        return resolve_static(Tenant::class, 'query')
            ->withoutEagerLoads()
            ->get(['id', 'email', 'website'])
            ->first(fn (Tenant $tenant): bool => $this->matchesTenantDomain($tenant, $domain));
    }

    protected function isInvoiceFile(Media $attachment): bool
    {
        if (! str_starts_with($attachment->mime_type ?? '', 'image/')) {
            return true;
        }

        return ! $attachment->getCustomProperty('is_inline')
            && $attachment->size >= 100 * 1024;
    }

    protected function matchesTenantDomain(Tenant $tenant, string $domain): bool
    {
        foreach ([$tenant->email, $tenant->website] as $value) {
            if (blank($value)) {
                continue;
            }

            $tenantDomain = $this->normalizeDomain($value);

            // `website` is only validated as a string, so ignore anything without a dot
            // to keep a stray value like "test" from matching every ".test" sender.
            if (! str_contains($tenantDomain, '.')) {
                continue;
            }

            if ($domain === $tenantDomain || str_ends_with($domain, '.' . $tenantDomain)) {
                return true;
            }
        }

        return false;
    }

    protected function normalizeDomain(?string $value): string
    {
        return Str::of($value ?? '')
            ->lower()
            ->trim()
            ->afterLast('@')
            ->replaceMatches('#^[a-z][a-z\d+.-]*://#', '')
            ->before('/')
            ->before(':')
            ->replaceMatches('#^www\.#', '')
            ->trim('.')
            ->value();
    }

    protected function stripQuotedReply(?string $body): ?string
    {
        if ($body === null) {
            return null;
        }

        $position = mb_strpos($body, '[flux:quote]');

        return $position === false
            ? $body
            : rtrim(mb_substr($body, 0, $position));
    }
}
