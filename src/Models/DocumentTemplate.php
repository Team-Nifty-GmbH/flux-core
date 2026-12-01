<?php

namespace FluxErp\Models;

use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\LogsActivity;
use Illuminate\Support\Collection;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class DocumentTemplate extends FluxModel implements InteractsWithDataTables
{
    use HasPackageFactory, HasUserModification, HasUuid, LogsActivity;

    protected static function booted(): void
    {
        static::saved(fn () => Once::flush());
        static::deleted(fn () => Once::flush());
    }

    public static function printTemplates(): Collection
    {
        return once(fn () => resolve_static(static::class, 'query')
            ->get(['id', 'model_type', 'name', 'is_signable', 'is_active'])
            ->keyBy('id'));
    }

    protected function casts(): array
    {
        return [
            'is_signable' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function getAvatarUrl(): ?string
    {
        return null;
    }

    public function getDescription(): ?string
    {
        return Str::of(html_entity_decode($this->html_body ?? ''))
            ->stripTags()
            ->limit()
            ->toString();
    }

    public function getLabel(): ?string
    {
        return $this->name;
    }

    public function getUrl(): ?string
    {
        return null;
    }

    public function printViewName(): string
    {
        return 'document-template-' . $this->getKey();
    }
}
