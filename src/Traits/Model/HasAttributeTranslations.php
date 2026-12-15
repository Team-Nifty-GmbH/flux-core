<?php

namespace FluxErp\Traits\Model;

use FluxErp\Actions\AttributeTranslation\DeleteAttributeTranslation;
use FluxErp\Actions\AttributeTranslation\UpsertAttributeTranslation;
use FluxErp\Models\AttributeTranslation;
use FluxErp\Models\Language;
use FluxErp\Support\Collection\TranslatableCollection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;

trait HasAttributeTranslations
{
    public ?array $translations = null;

    protected ?int $pendingTranslationLanguageId = null;

    abstract protected function translatableAttributes(): array;

    public static function getTranslatableAttributes(): array
    {
        return app(static::class)->translatableAttributes();
    }

    protected static function bootHasAttributeTranslations(): void
    {
        static::retrieved(function (Model $model): void {
            $languageId = static::resolveLanguageId();

            if (is_null($languageId)) {
                return;
            }

            // Localized in bulk once the model lands in its TranslatableCollection.
            $model->pendingTranslationLanguageId = $languageId;
        });

        static::saving(function (Model $model): void {
            $languageId = static::resolveLanguageId();

            // A model still pending holds base values, treating them as translations would delete the real ones.
            if (is_null($languageId)
                || $model->translations !== null
                || ! is_null($model->pendingTranslationLanguageId)
            ) {
                return;
            }

            foreach ($model->translatableAttributes() as $translatableAttribute) {
                if (! array_key_exists($translatableAttribute, $model->getAttributes())) {
                    continue;
                }

                $value = $model->getAttribute($translatableAttribute);

                if (is_null($value) && ! $model->exists) {
                    continue;
                }

                $model->translations[] = [
                    'language_id' => $languageId,
                    'attribute' => $translatableAttribute,
                    'value' => is_null($value) ? null : (string) $value,
                ];

                if ($model->exists) {
                    $model->setAttribute($translatableAttribute, $model->getRawOriginal($translatableAttribute));
                }
            }
        });

        static::saved(function (Model $model): void {
            if (! $model->translations) {
                return;
            }

            $existingTranslationIds = null;

            foreach ($model->translations as $translation) {
                if (blank(data_get($translation, 'value'))
                    || in_array(
                        data_get($translation, 'value'),
                        [
                            '<p></p>',
                            data_get(
                                $model->getPrevious(),
                                data_get($translation, 'attribute'),
                                $model->getAttribute(data_get($translation, 'attribute'))
                            ),
                        ],
                        true
                    )
                ) {
                    $existingTranslationIds ??= $model->attributeTranslations()
                        ->orderBy('id')
                        ->get(['id', 'language_id', 'attribute'])
                        ->mapWithKeys(fn (AttributeTranslation $attributeTranslation): array => [
                            $attributeTranslation->language_id . '|' . $attributeTranslation->attribute => $attributeTranslation->getKey(),
                        ]);

                    $translationKey = data_get($translation, 'language_id') . '|' . data_get($translation, 'attribute');

                    if ($attributeTranslationId = $existingTranslationIds->pull($translationKey)) {
                        DeleteAttributeTranslation::make([
                            'id' => $attributeTranslationId,
                        ])
                            ->validate()
                            ->execute();
                    }
                } else {
                    UpsertAttributeTranslation::make(
                        array_merge($translation, [
                            'model_type' => $model->getMorphClass(),
                            'model_id' => $model->getKey(),
                        ])
                    )
                        ->validate()
                        ->execute();
                }
            }
        });
    }

    protected static function resolveLanguageId(): ?int
    {
        $languageId = Session::get('selectedLanguageId');
        $default = resolve_static(Language::class, 'default');

        if (is_null($languageId)) {
            $locale = app()->getLocale();

            if ($locale === $default?->language_code) {
                return null;
            }

            $cacheKey = 'language_id_' . $locale;
            $languageId = Cache::memo()->get($cacheKey);

            if (is_null($languageId)) {
                $languageId = resolve_static(Language::class, 'query')
                    ->where('language_code', $locale)
                    ->value('id') ?? 0;

                // A locale without language is cached as 0 for a short while only, so it heals on its own.
                Cache::memo()->put($cacheKey, $languageId, $languageId ? null : now()->addMinutes(10));
            }

            $languageId = (int) $languageId ?: null;
        }

        if ($languageId === $default?->getKey()) {
            return null;
        }

        return $languageId;
    }

    public function attributeTranslationRules(): array
    {
        return [
            'translations' => 'array|nullable',
            'translations.*' => 'required|array',
            'translations.*.language_id' => 'required|integer',
            'translations.*.attribute' => [
                'required',
                'string',
                Rule::in($this->translatableAttributes()),
            ],
            'translations.*.value' => 'string|nullable',
        ];
    }

    public function attributeTranslations(): MorphMany
    {
        return $this->morphMany(AttributeTranslation::class, 'model');
    }

    public function getAttributeTranslation(string $attribute, int $languageId): ?string
    {
        return $this->attributeTranslations()
            ->where('language_id', $languageId)
            ->where('attribute', $attribute)
            ->value('value');
    }

    public function pullPendingTranslationLanguageId(): ?int
    {
        $languageId = $this->pendingTranslationLanguageId;
        $this->pendingTranslationLanguageId = null;

        return $languageId;
    }

    public function isTranslatable(string $attribute): bool
    {
        return in_array($attribute, $this->getTranslatableAttributes());
    }

    public function localize(?int $languageId = null): static
    {
        $languageId ??= static::resolveLanguageId();

        if (is_null($languageId)) {
            return $this;
        }

        $translations = $this->attributeTranslations()
            ->where('language_id', $languageId)
            ->whereIn('attribute', $this->translatableAttributes())
            ->pluck('value', 'attribute')
            ->toArray();

        $translations = array_intersect_key($translations, $this->getAttributes());

        if ($translations) {
            $this->fill($translations);
        }

        return $this;
    }

    public function newCollection(array $models = []): Collection
    {
        return app(TranslatableCollection::class, ['items' => $models]);
    }
}
