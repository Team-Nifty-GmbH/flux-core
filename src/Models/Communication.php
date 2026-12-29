<?php

namespace FluxErp\Models;

use FluxErp\Contracts\OffersPrinting;
use FluxErp\Contracts\Targetable;
use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Jobs\AssignOrderToCommunicationJob;
use FluxErp\Models\Pivots\Communicatable;
use FluxErp\Support\MediaLibrary\MediaAccess;
use FluxErp\Support\Scout\ScoutCustomize;
use FluxErp\Traits\Model\HasDefaultTargetableColumns;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasTags;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\Printable;
use FluxErp\Traits\Model\ReadableInSearch;
use FluxErp\Traits\Model\SoftDeletes;
use FluxErp\Traits\Scout\Searchable;
use FluxErp\View\Printing\Communication\CommunicationView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\CommunicationException;
use Meilisearch\Search\SearchResult;
use Psr\Http\Client\ClientExceptionInterface;
use Spatie\MediaLibrary\HasMedia;

class Communication extends FluxModel implements HasMedia, OffersPrinting, Targetable
{
    use HasDefaultTargetableColumns, HasPackageFactory, HasTags, HasUserModification, HasUuid, InteractsWithMedia,
        LogsActivity, Printable, ReadableInSearch, Searchable, SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (Communication $message): void {
            if ($message->isDirty('text_body')) {
                $message->text_body = html_entity_decode(
                    strip_tags($message->text_body ?? ''),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );
            }

            if (
                $message->isDirty('html_body')
                && $message->isClean('text_body')
                && ! trim($message->text_body)
            ) {
                $message->text_body = html_entity_decode(
                    strip_tags($message->html_body ?? ''),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );
            }

            if (! $message->date) {
                $message->date = now();
            }
        });
    }

    // Public static methods
    public static function timeframeColumns(): array
    {
        return [
            'date',
            'started_at',
            'ended_at',
            'created_at',
            'updated_at',
        ];
    }

    // Subject and sender first, then the plain text body.
    protected static function embedderDocumentTemplate(): ?string
    {
        return implode("\n", [
            '{{ doc.subject }}',
            '{{ doc.from }}',
            '{{ doc.text_body }}',
        ]);
    }

    protected function casts(): array
    {
        return [
            'from' => 'array',
            'to' => 'array',
            'cc' => 'array',
            'bcc' => 'array',
            'communication_type_enum' => CommunicationTypeEnum::class,
            'date' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'is_seen' => 'boolean',
            'is_flagged' => 'boolean',
        ];
    }

    // Relations
    public function addresses(): MorphToMany
    {
        return $this->morphedByMany(Address::class, 'communicatable', 'communicatable');
    }

    public function communicatables(): HasMany
    {
        return $this->hasMany(Communicatable::class);
    }

    public function contacts(): MorphToMany
    {
        return $this->morphedByMany(Contact::class, 'communicatable', 'communicatable');
    }

    public function mailAccount(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class);
    }

    public function mailFolder(): BelongsTo
    {
        return $this->belongsTo(MailFolder::class);
    }

    public function orders(): MorphToMany
    {
        return $this->morphedByMany(Order::class, 'communicatable', 'communicatable');
    }

    // Public methods
    /**
     * A mail is read in the list of all mails, in the mail accounts of the user and on every record it is linked to.
     */
    public function allowsMediaAccess(): bool
    {
        if (user_can_access_route('contacts.communications')) {
            return true;
        }

        if (
            $this->mail_account_id
            && user_can_access_route('mail')
            && auth()->user()->mailAccounts()->whereKey($this->mail_account_id)->exists()
        ) {
            return true;
        }

        return $this->communicatables()
            ->whereNot('communicatable_type', morph_alias(Communication::class))
            ->get(['communicatable_type', 'communicatable_id'])
            ->contains(fn (Communicatable $link): bool => resolve_static(
                MediaAccess::class,
                'allowsRecord',
                ['modelType' => $link->communicatable_type, 'modelId' => $link->communicatable_id]
            ));
    }

    public function assignOrderBySubject(): void
    {
        if (config('scout.driver') !== 'meilisearch' || blank($this->subject)) {
            return;
        }

        resolve_static(
            Order::class,
            'search',
            [
                'query' => $this->subject,
                'callback' => fn (
                    Indexes $meilisearch,
                    string $query,
                    array $options
                ): SearchResult => $meilisearch->search(
                    $query,
                    array_merge(
                        ['attributesToSearchOn' => ['invoice_number', 'order_number', 'commission']],
                        $options
                    )
                ),
            ]
        )
            ->first()
            ?->communications()
            ->syncWithoutDetaching([$this->getKey()]);
    }

    public function autoAssign(string $type, array|string $matchAgainst): void
    {
        $matchAgainst = Arr::wrap($matchAgainst);
        $typeColumn = match ($type) {
            'phone' => 'phone',
            'email' => 'email_primary',
            default => null,
        };

        if (is_null($typeColumn)) {
            throw new InvalidArgumentException('Invalid type: ' . $type);
        }

        if ($matchAgainst) {
            $addresses = resolve_static(Address::class, 'query')
                ->where(function (Builder $query) use ($matchAgainst, $typeColumn): void {
                    $query->whereIn($typeColumn, $matchAgainst)
                        ->orWhereHas('contactOptions', function (Builder $query) use ($matchAgainst): void {
                            $query->whereIn('value', $matchAgainst);
                        });
                })
                ->with('contact:id')
                ->get(['id', 'contact_id'])
                ->each(
                    fn (Address $address) => $address->communications()->attach($this->id)
                );

            $contacts = $addresses->pluck('contact')->unique();

            if ($contacts->isNotEmpty()) {
                $contacts->each(
                    fn (Contact $contact) => $contact->communications()->attach($this->id)
                );
            }
        }

        if ($type === 'email') {
            try {
                $this->assignOrderBySubject();
            } catch (ClientExceptionInterface|CommunicationException $exception) {
                report($exception);

                AssignOrderToCommunicationJob::dispatch($this)
                    ->delay(now()->addMinute())
                    ->afterCommit();
            }
        }
    }

    public function getEmailTemplateModelType(): ?string
    {
        return morph_alias(static::class);
    }

    public function getPrintViews(): array
    {
        return [
            'communication' => CommunicationView::class,
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('message')
            ->acceptsMimeTypes(['application/pdf'])
            ->useDisk('local')
            ->singleFile();

        $this->addMediaCollection('attachments')
            ->useDisk('local');
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }

    public function toSearchableArray(): array
    {
        return ScoutCustomize::make($this)
            ->except('html_body')
            ->toSearchableArray();
    }

    // Attributes
    protected function bccMail(): Attribute
    {
        return Attribute::get(
            fn () => array_column($this->bcc ?? [], 'mail') ?: $this->bcc ?: []
        );
    }

    protected function ccMail(): Attribute
    {
        return Attribute::get(
            fn () => array_column($this->cc ?? [], 'mail') ?: $this->cc ?: []
        );
    }

    protected function fromMail(): Attribute
    {
        return Attribute::get(
            fn () => Str::between($this->from ?? '', '<', '>') ?: $this->from ?: null
        );
    }

    protected function mailAddresses(): Attribute
    {
        return Attribute::get(
            fn () => array_unique(
                array_merge(
                    [$this->from_mail],
                    $this->to_mail ?? [],
                    $this->cc_mail ?? [],
                    $this->bcc_mail ?? [],
                )
            )
        );
    }

    protected function toMail(): Attribute
    {
        return Attribute::get(
            fn () => array_column($this->to ?? [], 'mail') ?: $this->to ?: []
        );
    }

    // Protected methods
    protected function broadcastWithout(): array
    {
        // exclude the body from broadcasting as the payload might be too large
        return [
            'text_body',
            'html_body',
        ];
    }

    // Calls, letters and mails without an account belong to nobody in particular
    protected function scopeReadable(Builder $query): void
    {
        $user = auth()->user();

        $query->where(fn (Builder $query) => $query
            ->whereNull($this->qualifyColumn('mail_account_id'))
            ->when(
                $user && method_exists($user, 'mailAccounts'),
                fn (Builder $query) => $query->orWhereIn(
                    $this->qualifyColumn('mail_account_id'),
                    $user->mailAccounts()->select(
                        $user->mailAccounts()->getRelated()->getQualifiedKeyName()
                    )
                )
            )
        );
    }
}
