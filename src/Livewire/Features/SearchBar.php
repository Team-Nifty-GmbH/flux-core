<?php

namespace FluxErp\Livewire\Features;

use Exception;
use FluxErp\Traits\Livewire\Actions;
use FluxErp\Traits\Scout\Searchable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\WithPagination;
use Meilisearch\Contracts\HybridSearchOptions;
use Meilisearch\Contracts\SearchQuery;
use ReflectionMethod;

class SearchBar extends Component
{
    use Actions, WithPagination;

    public ?array $load = null;

    public bool $mobile = false;

    public array $modelLabels = [];

    public array $return = [];

    public string $search = '';

    #[Locked]
    public array|string $searchModel = '';

    public bool $show = false;

    public function mount(): void
    {
        if ($this->searchModel === '') {
            $this->searchModel = collect(Relation::morphMap())
                ->map(fn (string $model) => resolve_static($model, 'class'))
                ->filter(fn (string $class) => in_array(
                    Searchable::class,
                    class_uses_recursive($class)
                )
                    && method_exists($class, 'detailRoute')
                    && method_exists($class, 'getLabel')
                )
                ->values()
                ->toArray();
        }

        $this->searchModel = $this->filterByDetailRoutePermission((array) $this->searchModel);

        foreach ((array) $this->searchModel as $searchModel) {
            $this->modelLabels[$searchModel] = [
                'label' => __(Str::of(morph_alias($searchModel))->plural()->headline()->toString()),
                'icon' => method_exists($searchModel, 'icon') ? $searchModel::icon()->getSvg() : null,
            ];
        }
    }

    public function render(): View|Factory|Application
    {
        return view(
            $this->mobile
                ? 'flux::livewire.features.search-bar-mobile'
                : 'flux::livewire.features.search-bar',
            ['results' => $this->return]
        );
    }

    #[Renderless]
    public function showDetail(string $model, int $id): void
    {
        if (! user_can_view_model_detail($model)) {
            $this->toast()
                ->error(__('Record not found'))
                ->send();

            return;
        }

        /** @var Model $model */
        $modelInstance = resolve_static($model, 'query')->whereKey($id)->first();

        if (! $modelInstance) {
            $this->toast()
                ->error(__('Record not found'))
                ->send();

            return;
        }

        if ($this->mobile) {
            $this->modalClose('search-bar-mobile-modal');
        } else {
            $this->js(<<<'JS'
                showDropdown = false;
            JS);
        }

        $this->redirect($modelInstance->detailRoute(), true);
    }

    public function updatedSearch(): void
    {
        if ($this->search) {
            if (is_array($this->searchModel)) {
                $return = [];
                $ids = config('scout.driver') === 'meilisearch'
                    ? $this->searchMeilisearchIds()
                    : null;
                foreach ($this->searchModel as $model) {
                    if (! is_null($ids) && ! data_get($ids, $model)) {
                        continue;
                    }

                    try {
                        $result = (
                            is_null($ids)
                                ? resolve_static($model, 'search', ['query' => $this->search])
                                    ->toEloquentBuilder()
                                : resolve_static($model, 'query')
                                    ->whereKey($ids[$model])
                                    ->orderByRaw('FIELD(' . app($model)->getKeyName() . ', '
                                        . implode(',', array_map('intval', $ids[$model])) . ')')
                        )
                            ->latest()
                            ->limit(5)
                            ->get()
                            ->filter(fn ($item) => $item->detailRoute())
                            ->map(fn (Model $item) => [
                                'id' => $item->getKey(),
                                'label' => $item->getLabel(),
                                'src' => method_exists($item, 'getAvatarUrl') ? $item->getAvatarUrl() : null,
                            ]);

                        if (count($result)) {
                            $return[$model] = collect($result)->toArray();
                        }
                    } catch (Exception) {
                        // ignore
                    }

                    if (count($return) >= 10) {
                        break;
                    }
                }

                $this->return = $return;
            } else {
                $result = resolve_static($this->searchModel, 'search', ['query' => $this->search])
                    ->paginate();

                if ($this->load && $result && $result instanceof LengthAwarePaginator) {
                    $result->load($this->load);
                }

                $this->return = count($result->items()) ? $result->items() : null;
                $this->show = true;
            }
        } else {
            $this->return = [];
        }

        $this->skipRender();
    }

    protected function filterByDetailRoutePermission(array $models): array
    {
        return array_values(array_filter(
            $models,
            fn (string $model): bool => user_can_view_model_detail($model)
        ));
    }

    /**
     * The matching ids per model from one Meilisearch multi search instead of one request per
     * model. With semantic search the query is embedded here once per scoutQueryVector
     * implementation; otherwise every index calls the embedder again, one after another.
     */
    protected function searchMeilisearchIds(): array
    {
        $builders = array_map(
            fn (string $model) => resolve_static($model, 'search', ['query' => $this->search]),
            $this->searchModel
        );

        $keywordQueries = array_map(
            fn (Builder $builder): SearchQuery => new SearchQuery()
                ->setIndexUid($builder->index ?: $builder->model->searchableAs())
                ->setQuery($builder->query)
                ->setLimit(20)
                ->setAttributesToRetrieve([$builder->model->getScoutKeyName()]),
            $builders
        );

        $vectors = [];
        $queries = array_map(function (Builder $builder, SearchQuery $keywordQuery) use (&$vectors): SearchQuery {
            $query = clone $keywordQuery;

            if (! $hybrid = data_get($builder->options, 'hybrid')) {
                return $query;
            }

            $method = new ReflectionMethod($builder->model, 'scoutQueryVector');
            $implementation = $method->getFileName() . ':' . $method->getStartLine();
            if (! array_key_exists($implementation, $vectors)) {
                $vectors[$implementation] = $builder->model::scoutQueryVector($this->search);
            }

            // Without a vector the search stays keyword only, Meilisearch would otherwise embed the
            // query per index.
            if ($vector = $vectors[$implementation]) {
                $query->setVector($vector)
                    ->setHybrid(
                        new HybridSearchOptions()
                            ->setEmbedder(data_get($hybrid, 'embedder'))
                            ->setSemanticRatio(data_get($hybrid, 'semanticRatio'))
                    )
                    ->setRankingScoreThreshold(
                        data_get($builder->options, 'rankingScoreThreshold')
                    );
            }

            return $query;
        }, $builders, $keywordQueries);

        $multiSearch = fn (array $queries): array => data_get(
            app(EngineManager::class)
                ->engine()
                ->multiSearch($queries),
            'results'
        ) ?? [];

        try {
            $results = $multiSearch($queries);
        } catch (Exception) {
            if ($queries == $keywordQueries) {
                return [];
            }

            try {
                $results = $multiSearch($keywordQueries);
            } catch (Exception) {
                return [];
            }
        }

        $ids = [];
        foreach ($builders as $index => $builder) {
            $ids[get_class($builder->model)] = Arr::pluck(
                data_get($results, $index . '.hits') ?? [],
                $builder->model->getScoutKeyName()
            );
        }

        return $ids;
    }
}
