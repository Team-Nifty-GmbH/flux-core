<?php

namespace FluxErp\Models;

use FluxErp\Enums\DocumentReviewStateEnum;
use FluxErp\Models\Pivots\Categorizable;
use FluxErp\Models\Scopes\ExcludeDocumentsScope;
use FluxErp\Support\MediaLibrary\MediaCollection;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\ResolvesRelationsThroughContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media as BaseMedia;

class Media extends BaseMedia
{
    use HasPackageFactory, LogsActivity, ResolvesRelationsThroughContainer;

    public const int PRIVATE_URL_TTL_MINUTES = 5;

    protected static bool $serializesLinks = true;

    public bool $isTemporary = false;

    public ?string $path = null;

    protected $guarded = [
        'id',
        'created_at',
        'updated_at',
    ];

    protected $hidden = [
        'disk',
        'conversions_disk',
        'manipulations',
        'responsive_images',
        'order_column',
    ];

    protected $appends = [
        'original_url',
        'preview_url',
        'thumb_url',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(app(ExcludeDocumentsScope::class));

        static::creating(function (Media $media): void {
            if ($media->disk !== 'public') {
                $media->conversions_disk = $media->disk;
            }
        });

        static::deleting(function (Media $media): void {
            if ($media->isLocked()) {
                throw ValidationException::withMessages([
                    'id' => [__('Documents are kept until their retention period ends.')],
                ]);
            }
        });
    }

    // Public static methods
    /**
     * Counts by record and leaves the disk alone, a record whose file is missing counts as well.
     */
    public static function countAwaitingMove(): int
    {
        return (int) resolve_static(static::class, 'query')
            ->withoutGlobalScopes()
            ->where('disk', 'public')
            ->selectRaw(
                'model_type, CASE WHEN model_type = ? THEN model_id END AS model_id,'
                . ' collection_name, COUNT(*) AS media_count',
                [morph_alias(MediaFolder::class)]
            )
            ->groupByRaw('1, 2, 3')
            ->get()
            ->reject(fn (Media $media): bool => $media->getTargetDiskName() === 'public')
            ->sum('media_count');
    }

    /**
     * For output with columns picked by the client, where a link would leave without a check of its record.
     */
    public static function withoutLinks(callable $callback): mixed
    {
        $previous = self::$serializesLinks;
        self::$serializesLinks = false;

        try {
            return $callback();
        } finally {
            self::$serializesLinks = $previous;
        }
    }

    protected function casts(): array
    {
        return [
            'document_date' => 'date',
            'retain_until' => 'date',
            'review_state' => DocumentReviewStateEnum::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function getThumbUrlAttribute(): string
    {
        return $this->hasGeneratedConversion('thumb_400x400')
            ? $this->getUrl('thumb_400x400')
            : '';
    }

    // Relations
    public function category(): MorphToMany
    {
        return $this->morphToMany(Category::class, 'categorizable', 'categorizable')
            ->using(Categorizable::class);
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    public function nextVersion(): HasOne
    {
        return $this->hasOne(Media::class, 'previous_version_id')
            ->withoutGlobalScope(ExcludeDocumentsScope::class)
            ->where('review_state', '!=', DocumentReviewStateEnum::Rejected);
    }

    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'previous_version_id')
            ->withoutGlobalScope(ExcludeDocumentsScope::class);
    }

    public function printJobs(): HasMany
    {
        return $this->hasMany(PrintJob::class);
    }

    public function temporaryUpload(): BelongsTo
    {
        // When using the base method from spatie media this method throws an exception.
        // Thats why we override the method here and return an empty BelongsTo.
        return new BelongsTo(static::query(), new static(), '', '', '');
    }

    // Public methods
    public function calculateChecksum(): string
    {
        $context = hash_init('sha256');
        $stream = $this->stream();
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }

    /**
     * Reads through the disk, remote disks have no local path.
     */
    public function contentHash(): ?string
    {
        $stream = rescue(fn () => $this->stream(), report: false);

        if (! is_resource($stream)) {
            return null;
        }

        $context = hash_init('md5');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }

    public function getCollection(): ?MediaCollection
    {
        return $this->model?->getMediaCollection($this->collection_name);
    }

    /**
     * The disk the record's model wants this file on, regardless of where it is now.
     */
    public function getTargetDiskName(): string
    {
        $class = morphed_model($this->model_type);

        if (! $class || ! method_exists($class, 'storesMediaPrivately')) {
            return 'public';
        }

        $model = $this->model_type === morph_alias(MediaFolder::class)
            ? resolve_static(MediaFolder::class, 'query')
                ->withTrashed()
                ->whereKey($this->model_id)
                ->first()
            : app($class);

        return $model?->storesMediaPrivately()
            ? $model->getMediaDiskName($this->collection_name)
            : 'public';
    }

    public function hasIntactFile(): bool
    {
        return ! is_null($this->checksum)
            && rescue(
                fn () => hash_equals($this->checksum, $this->calculateChecksum()),
                false,
                false
            );
    }

    public function isLocked(): bool
    {
        return $this->retain_until?->gte(today()) ?? false;
    }

    public function getPath(string $conversionName = ''): string
    {
        return $this->path ?? parent::getPath($conversionName);
    }

    public function isReadOnly(): bool
    {
        return (
            $this->model
            && method_exists($this->model, 'isReadOnlyMediaCollection')
            && $this->model->isReadOnlyMediaCollection($this->collection_name ?? '')
        )
            || (
                $this->model instanceof MediaFolder
                && $this->model->isReadOnly()
            );
    }

    public function setIsTemporary(bool $isTemporary = true): static
    {
        $this->isTemporary = $isTemporary;

        return $this;
    }

    public function setPath(string $path): static
    {
        $this->path = $path;

        return $this;
    }

    public function stream(string $conversion = '')
    {
        if ($this->path) {
            return fopen($this->path, 'rb');
        }

        return parent::stream($conversion);
    }

    protected function scopeDocuments(Builder $query): void
    {
        $query->withoutGlobalScope(ExcludeDocumentsScope::class)
            ->whereNotNull($query->qualifyColumn('document_type_id'));
    }

    protected function getArrayableAppends(): array
    {
        return self::$serializesLinks
            ? parent::getArrayableAppends()
            : array_diff(parent::getArrayableAppends(), ['original_url', 'preview_url', 'thumb_url']);
    }
}
