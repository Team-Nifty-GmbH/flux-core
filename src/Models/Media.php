<?php

namespace FluxErp\Models;

use FluxErp\Models\Pivots\Categorizable;
use FluxErp\Support\MediaLibrary\MediaCollection;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\ResolvesRelationsThroughContainer;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Spatie\MediaLibrary\MediaCollections\Models\Media as BaseMedia;

class Media extends BaseMedia
{
    use HasPackageFactory, LogsActivity, ResolvesRelationsThroughContainer;

    public const int PRIVATE_URL_TTL_MINUTES = 5;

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
        static::creating(function (Media $media): void {
            if ($media->disk !== 'public') {
                $media->conversions_disk = $media->disk;
            }
        });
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
}
