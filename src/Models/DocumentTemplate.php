<?php

namespace FluxErp\Models;

use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class DocumentTemplate extends FluxModel implements InteractsWithDataTables
{
    use HasPackageFactory, HasUserModification, HasUuid, LogsActivity;

    protected static function booted(): void
    {
        static::saved(fn () => app()->forgetInstance('flux.document-templates'));
        static::deleted(fn () => app()->forgetInstance('flux.document-templates'));
    }

    public static function printTemplates(): Collection
    {
        return app('flux.document-templates');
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

    public function isOrderTypePrintLayout(): bool
    {
        $printViewName = $this->printViewName();

        return resolve_static(OrderType::class, 'query')
            ->where(
                fn (Builder $query) => $query->whereJsonContains('print_layouts', $printViewName)
                    ->orWhereJsonContains('post_stock_print_layouts', $printViewName)
                    ->orWhereJsonContains('reserve_stock_print_layouts', $printViewName)
            )
            ->exists();
    }

    public function printViewName(): string
    {
        return 'document-template-' . $this->getKey();
    }
}
