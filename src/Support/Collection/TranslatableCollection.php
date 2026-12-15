<?php

namespace FluxErp\Support\Collection;

use FluxErp\Models\AttributeTranslation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Session;

class TranslatableCollection extends Collection
{
    public function __construct($items = [])
    {
        parent::__construct($items);

        $this->localizePending();
    }

    public function localize(?int $languageId = null)
    {
        $languageId ??= Session::get('selectedLanguageId');

        if (is_null($languageId)) {
            return $this;
        }

        return $this->transform(fn ($model) => $model->localize($languageId));
    }

    protected function localizePending(): void
    {
        $groups = [];
        foreach ($this->items as $model) {
            if (! $model instanceof Model
                || ! method_exists($model, 'pullPendingTranslationLanguageId')
                || is_null($languageId = $model->pullPendingTranslationLanguageId())
                || is_null($model->getKey())
            ) {
                continue;
            }

            $groups[$model->getMorphClass()][$languageId][] = $model;
        }

        foreach ($groups as $morphClass => $languages) {
            foreach ($languages as $languageId => $models) {
                $translations = resolve_static(AttributeTranslation::class, 'query')
                    ->where('model_type', $morphClass)
                    ->whereIntegerInRaw('model_id', array_map(fn (Model $model) => $model->getKey(), $models))
                    ->where('language_id', $languageId)
                    ->whereIn('attribute', $models[0]->getTranslatableAttributes())
                    ->orderBy('id')
                    ->get(['model_id', 'attribute', 'value'])
                    ->groupBy('model_id');

                foreach ($models as $model) {
                    if ($modelTranslations = $translations->get($model->getKey())) {
                        // Only loaded columns, a translation must not add a column a partial select left out.
                        $model->fill(array_intersect_key(
                            $modelTranslations->pluck('value', 'attribute')->all(),
                            $model->getAttributes()
                        ));
                    }
                }
            }
        }
    }
}
