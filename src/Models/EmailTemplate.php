<?php

namespace FluxErp\Models;

use FluxErp\Traits\Model\HasAttributeTranslations;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Scout\Searchable;
use Illuminate\Database\Eloquent\Casts\AsHtmlString;
use Illuminate\Database\Eloquent\Casts\AsStringable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class EmailTemplate extends FluxModel implements HasMedia, InteractsWithDataTables
{
    use HasAttributeTranslations, HasPackageFactory, HasUserModification, HasUuid, InteractsWithMedia, Searchable;

    protected $guarded = [
        'id',
    ];

    protected function casts(): array
    {
        return [
            'to' => 'array',
            'cc' => 'array',
            'bcc' => 'array',
            'subject' => AsStringable::class,
            'html_body' => AsHtmlString::class,
        ];
    }

    // Relations
    public function orderTypes(): HasMany
    {
        return $this->hasMany(OrderType::class);
    }

    // Public methods
    public function getAvatarUrl(): ?string
    {
        return null;
    }

    public function getDescription(): ?string
    {
        return Str::of(
            html_entity_decode(
                $this->subject ?? $this->html_body?->toHtml() ?? $this->text_body ?? ''
            )
        )
            ->stripTags()
            ->limit();
    }

    public function getLabel(): ?string
    {
        return $this->name;
    }

    public function getUrl(): ?string
    {
        return null;
    }

    // Attributes
    protected function textBody(): Attribute
    {
        return Attribute::get(
            fn (?string $value) => $value
                ? Str::of($value)
                : Str::of($this->html_body?->toHtml() ?? '')
                    // without the tag next to it a directive would stick to a word, and Blade does not compile it there
                    ->replaceMatches('/(?<=>)(?=@\w)|@\w+(?=<)/', '$0 ')
                    ->stripTags()
        );
    }

    // Protected methods
    protected function translatableAttributes(): array
    {
        return [
            'subject',
            'html_body',
            'text_body',
        ];
    }
}
