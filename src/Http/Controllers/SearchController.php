<?php

namespace FluxErp\Http\Controllers;

use FluxErp\Contracts\ExcludedFromSearch;
use FluxErp\Models\Activity;
use FluxErp\Models\Category;
use FluxErp\Models\Media;
use FluxErp\Models\Scopes\ReadableInSearchScope;
use FluxErp\Models\Token;
use FluxErp\Support\MediaLibrary\MediaAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Scout\Searchable;
use Laravel\Scout\SearchableScope;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Spatie\EloquentSortable\Sortable;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class SearchController extends Controller
{
    protected ?array $searchColumns = null;

    public function __invoke(Request $request, ?string $model = null)
    {
        $this->searchColumns = $request->attributes->get('searchColumns');

        // check if $model is a morph alias
        $model = morphed_model($model) ?? $model;
        $model = qualify_model(str_replace('/', '\\', $model));

        abort_unless(class_exists($model) && is_a($model, Model::class, true), 404);

        abort_if(is_a($model, ExcludedFromSearch::class, true), 403);

        $this->guardRequest(app($model), $request);

        $request->attributes->set(
            ReadableInSearchScope::REQUEST_ATTRIBUTE,
            ! $request->user() instanceof Token && ! $request->user()?->hasRole('Super Admin')
        );

        $isSearchable = in_array(
            Searchable::class,
            class_uses_recursive(resolve_static($model, 'class'))
        );

        abort_if(! $isSearchable && ! $request->input('searchFields'), 404);

        Event::dispatch('tall-datatables-searching', $request);

        if (! blank($request->input('selected')) && blank($request->input('search'))) {
            $selected = Arr::wrap($request->input('selected'));
            $optionValue = $request->input('option-value') ?: (app($model))->getKeyName();

            $query = resolve_static($model, 'query')
                ->withoutGlobalScopes([SoftDeletingScope::class])
                ->whereIn($optionValue, $selected);

            $constrained = $query->clone();
            $this->applyRequestConstraints($constrained, $request, $model);
            $result = $constrained->get();

            $missing = array_diff($selected, $result->pluck($optionValue)->all());

            if ($missing) {
                $result = $result->concat($query->whereIn($optionValue, $missing)->get());
            }

            return $this->formatAndDispatch($result, $model, $request);
        } elseif ($request->has('search') && $isSearchable && ! $request->input('searchFields')) {
            /** @var Builder $perPageSearch */
            $perPageSearch = count(Arr::except(
                app($model)->getGlobalScopes(),
                [
                    SoftDeletingScope::class,
                    SearchableScope::class,
                    ...$request->attributes->get(ReadableInSearchScope::REQUEST_ATTRIBUTE)
                        ? []
                        : [ReadableInSearchScope::class],
                ]
            )) === 0 ? 20 : 1000;

            $query = ! is_string($request->input('search'))
                ? resolve_static($model, 'query')->limit(20)
                : resolve_static($model, 'search', ['query' => $request->input('search')])
                    ->toEloquentBuilder(highlight: [], perPage: $perPageSearch);
        } elseif ($request->has('search')) {
            $query = resolve_static($model, 'query');
            $query->where(function (Builder $query) use ($request): void {
                foreach (Arr::wrap($request->input('searchFields')) as $field) {
                    str_contains($field, '.')
                        ? $query->orWhereRelation(
                            Str::beforeLast($field, '.'),
                            Str::afterLast($field, '.'),
                            'like',
                            '%' . $request->input('search') . '%'
                        )
                        : $query->orWhere($field, 'like', '%' . $request->input('search') . '%');
                }
            });
        } else {
            /** @var Builder $query */
            $query = resolve_static($model, 'query');
        }

        if ($request->has('with')) {
            $query->with(
                array_map(
                    fn (mixed $relation): mixed => is_string($relation) && str_contains($relation, ':')
                        ? Str::before($relation, ':') . ':'
                            . implode(',', $this->plainColumns(explode(',', Str::after($relation, ':'))))
                        : $relation,
                    Arr::wrap($request->input('with'))
                )
            );
        }

        if ($request->has('limit')) {
            $query->limit($request->input('limit'));
        } else {
            // Categories are picked by browsing the open list, ten rows hide the rest.
            $query->limit(
                is_a(resolve_static($model, 'class'), resolve_static(Category::class, 'class'), true) ? 100 : 10
            );
        }

        if ($request->has('orderBy')) {
            $query->orderBy($request->input('orderBy'), $request->input('orderDirection') ?: 'asc');
        }

        $this->applyRequestConstraints($query, $request, $model);

        $result = $query
            ->when(
                is_a(resolve_static($model, 'class'), Sortable::class, true),
                fn (Builder $query): Builder => $query->ordered()
            )
            ->latest()
            ->get();

        if ($request->has('appends')) {
            $result->each(function ($item) use ($request): void {
                $item->append(array_intersect($item->getAppends(), Arr::wrap($request->input('appends'))));
            });
        }

        return $this->formatAndDispatch($result, $model, $request);
    }

    protected function applyRequestConstraints(Builder $query, Request $request, string $model): void
    {
        if ($request->has('where')) {
            $query->where($request->input('where'));
        }

        if ($request->has('whereIn')) {
            foreach ($request->input('whereIn') as $whereIn) {
                $whereIn[1] = Arr::wrap($whereIn[1]);
                $query->whereIn(...$whereIn);
            }
        }

        if ($request->has('whereNotIn')) {
            foreach ($request->input('whereNotIn') as $whereNotIn) {
                $whereNotIn[1] = Arr::wrap($whereNotIn[1]);
                $query->whereNotIn(...$whereNotIn);
            }
        }

        if ($request->has('whereNull')) {
            $query->whereNull(...$request->input('whereNull'));
        }

        if ($request->has('whereNotNull')) {
            $query->whereNotNull(...$request->input('whereNotNull'));
        }

        if ($request->has('whereBetween')) {
            $query->whereBetween(...$request->input('whereBetween'));
        }

        if ($request->has('whereNotBetween')) {
            $query->whereNotBetween(...$request->input('whereNotBetween'));
        }

        if ($request->has('whereDate')) {
            $query->whereDate(...$request->input('whereDate'));
        }

        if ($request->has('whereMonth')) {
            $query->whereMonth(...$request->input('whereMonth'));
        }

        if ($request->has('whereDay')) {
            $query->whereDay(...$request->input('whereDay'));
        }

        if ($request->has('whereYear')) {
            $query->whereYear(...$request->input('whereYear'));
        }

        if ($request->has('whereTime')) {
            $query->whereTime(...$request->input('whereTime'));
        }

        if ($request->has('select')) {
            $query->select($this->plainColumns(Arr::wrap($request->input('select'))));
        }

        if ($request->has('whereDoesntHave')) {
            $whereDoesntHave = $request->input('whereDoesntHave');
            if (is_array($whereDoesntHave) && array_is_list($whereDoesntHave)) {
                foreach ($whereDoesntHave as $relation) {
                    $query->whereDoesntHave($relation);
                }
            } else {
                $query->whereDoesntHave($whereDoesntHave);
            }
        }

        if ($request->has('whereHas')) {
            $whereHas = $request->input('whereHas');
            if (is_array($whereHas) && array_is_list($whereHas)) {
                foreach ($whereHas as $relation) {
                    $query->whereHas($relation);
                }
            } else {
                $query->whereHas($whereHas);
            }
        }

        if ($request->has('whereRelation')) {
            $query->whereRelation(...$request->input('whereRelation'));
        }

        if ($request->has('whereDoesntHaveRelation')) {
            $query->whereDoesntHaveRelation(...$request->input('whereDoesntHaveRelation'));
        }

        if ($request->has('doesntHave')) {
            $query->doesntHave(...$request->input('doesntHave'));
        }

        // Add local scopes to query
        $scopes = $request->input('scopes');
        if (is_array($scopes) && $scopes) {
            /** @var Model $modelInstance */
            $modelInstance = app($model);
            foreach ($scopes as $scope => $params) {
                if ($modelInstance->hasNamedScope($scope)) {
                    if (is_array($params)) {
                        $query->{$scope}(...$params);
                    } else {
                        $query->{$scope}($params);
                    }
                }
            }
        }
    }

    protected function columnsOf(mixed $where): array
    {
        if (! is_array($where)) {
            return [$where];
        }

        $columns = [];
        foreach ($where as $key => $value) {
            abort_if(is_numeric($key) && is_array($value) && count($value) > 3, 422);

            $columns = array_merge(
                $columns,
                is_numeric($key) && is_array($value) ? $this->columnsOf(Arr::first($value)) : [$key]
            );
        }

        return $columns;
    }

    protected function formatAndDispatch(Collection $result, string $model, Request $request)
    {
        if (is_a(app($model), InteractsWithDataTables::class)) {
            $result = $result->map(function ($item) use ($request): array {
                $formatted = array_merge(
                    [
                        'id' => $item->getKey(),
                        'label' => $item->getLabel() ?? '-',
                        'description' => $item->getDescription(),
                        'image' => $item->getAvatarUrl(),
                    ],
                    $this->visibleOnly($item, Arr::wrap($request->input('fields', []))),
                    $this->visibleOnly($item, Arr::wrap($request->input('appends', []))),
                );

                $mapping = Arr::wrap($request->input('mapping', []));
                $avatarUrl = data_get($formatted, 'image');

                // mapping sources are limited to what the response already exposes above
                $this->hideEncrypted($formatted);
                $exposed = collect($formatted)->toArray();

                foreach ($mapping as $target => $source) {
                    data_set($formatted, $target, data_get($exposed, $source));
                }

                $formatted = $this->toPlainText($formatted);

                // the avatar is a url, not display text, so it keeps its full value
                if (! array_key_exists('image', $mapping)) {
                    $formatted['image'] = $avatarUrl;
                }

                return $formatted;
            });
        }

        $this->hideEncrypted($result->all());
        $result = $this->visibleMedia($result);

        Event::dispatch('tall-datatables-searched', [$request, $result]);

        return $result;
    }

    protected function guardColumns(?Model $model, mixed $columns): void
    {
        abort_unless($model, 422);

        $hidden = array_map(
            strtolower(...),
            array_merge($this->hiddenColumns($model), encrypted_attributes($model))
        );

        foreach ($this->columnsOf($columns) as $column) {
            if (is_string($column)) {
                $column = Str::afterLast(Str::before(Str::before(strtolower($column), ' as '), '->'), '.');

                abort_if(in_array(trim($column), $hidden, true), 403);
                abort_if(
                    ! is_null($this->searchColumns) && ! in_array(trim($column), $this->searchColumns, true),
                    403
                );
            }
        }
    }

    protected function guardRequest(Model $model, Request $request): void
    {
        foreach (Arr::wrap($request->input('searchFields')) as $field) {
            abort_unless(is_string($field), 422);

            $this->guardColumns(
                str_contains($field, '.') ? $this->relatedModel($model, Str::beforeLast($field, '.')) : $model,
                Str::afterLast($field, '.')
            );
        }

        foreach (['with', 'whereHas', 'whereDoesntHave'] as $parameter) {
            foreach ($this->listArguments($request->input($parameter), PHP_INT_MAX) as $relation) {
                $this->relatedModel(
                    $model,
                    $parameter === 'with' && is_string($relation) ? Str::before($relation, ':') : $relation
                );
            }
        }

        foreach ([
            'whereNull' => [1, 1],
            'whereNotNull' => [1, 1],
            'whereBetween' => [2, 2],
            'whereNotBetween' => [2, 2],
            'whereDate' => [2, 3],
            'whereMonth' => [2, 3],
            'whereDay' => [2, 3],
            'whereYear' => [2, 3],
            'whereTime' => [2, 3],
        ] as $parameter => [$min, $booleanIndex]) {
            if ($request->has($parameter)) {
                $this->guardColumns(
                    $model,
                    data_get(
                        $this->spreadArguments($request->input($parameter), $min, $booleanIndex + 1, $booleanIndex),
                        0
                    )
                );
            }
        }

        foreach (['whereIn', 'whereNotIn'] as $parameter) {
            foreach (Arr::wrap($request->input($parameter)) as $arguments) {
                $this->guardColumns($model, data_get($this->spreadArguments($arguments, 2, 3, 2), 0));
            }
        }

        foreach (['whereRelation', 'whereDoesntHaveRelation'] as $parameter) {
            if ($request->has($parameter)) {
                $arguments = $this->spreadArguments($request->input($parameter), 2, 4);
                $this->guardColumns($this->relatedModel($model, data_get($arguments, 0)), data_get($arguments, 1));
            }
        }

        if ($request->has('doesntHave')) {
            $this->relatedModel($model, data_get($this->spreadArguments($request->input('doesntHave'), 1, 2, 1), 0));
        }

        foreach (['orderBy', 'option-value'] as $parameter) {
            abort_unless(is_null($request->input($parameter)) || is_string($request->input($parameter)), 422);
            $this->guardColumns($model, $request->input($parameter));
        }

        $orderDirection = $request->input('orderDirection') ?: 'asc';
        abort_unless(is_string($orderDirection) && in_array(strtolower($orderDirection), ['asc', 'desc'], true), 422);

        $this->guardColumns($model, $request->input('where'));
    }

    // activity rows carry the logged attributes of their subject, hidden ones included
    protected function hiddenColumns(Model $model): array
    {
        return $model instanceof Activity
            ? array_merge($model->getHidden(), ['attribute_changes', 'properties'])
            : $model->getHidden();
    }

    // models without a label and relations are serialized as a whole, their encrypted values stay out
    protected function hideEncrypted(mixed $value, array &$seen = []): void
    {
        if ($value instanceof Model) {
            if (isset($seen[spl_object_id($value)])) {
                return;
            }

            $seen[spl_object_id($value)] = true;
            $value->makeHidden(encrypted_attributes($value));
            $value = $value->getRelations();
        }

        if (is_array($value) || $value instanceof Enumerable) {
            foreach ($value as $item) {
                $this->hideEncrypted($item, $seen);
            }
        }
    }

    protected function isRelation(Model $model, string $name): bool
    {
        if ($model->relationResolver($model::class, $name)) {
            return true;
        }

        if (! method_exists($model, $name)) {
            return false;
        }

        $method = new ReflectionMethod($model, $name);
        $returnType = $method->getReturnType();

        return $method->isPublic()
            && ! $method->isStatic()
            && $returnType
            && collect($returnType instanceof ReflectionUnionType ? $returnType->getTypes() : [$returnType])
                ->every(fn (ReflectionType $type): bool => $type instanceof ReflectionNamedType
                    && is_a($type->getName(), Relation::class, true)
                );
    }

    protected function listArguments(mixed $arguments, int $max, ?int $booleanIndex = null): array
    {
        $arguments = Arr::wrap($arguments);

        abort_unless(array_is_list($arguments) && count($arguments) <= $max, 422);

        if (! is_null($booleanIndex) && array_key_exists($booleanIndex, $arguments)) {
            abort_unless(
                is_string($arguments[$booleanIndex])
                    && in_array(strtolower($arguments[$booleanIndex]), ['and', 'or'], true),
                422
            );
        }

        return $arguments;
    }

    // an alias or another spelling would rename a hidden column past the model's hidden list
    protected function plainColumns(array $columns): array
    {
        return array_values(preg_grep('/^([a-z0-9_]+\.)?([a-z0-9_]+|\*)$/', array_filter($columns, 'is_string')));
    }

    protected function relatedModel(Model $model, mixed $path): ?Model
    {
        abort_unless(is_string($path), 422);

        foreach (explode('.', $path) as $name) {
            abort_unless($model && $this->isRelation($model, $name), 422);
            abort_if(
                in_array(
                    strtolower($name),
                    array_map(strtolower(...), $model->getHidden()),
                    true
                ),
                403
            );

            $relation = $model->{$name}();
            $model = $relation instanceof MorphTo ? null : $relation->getRelated();
            abort_if($model instanceof ExcludedFromSearch, 403);
        }

        return $model;
    }

    protected function spreadArguments(mixed $arguments, int $min, int $max, ?int $booleanIndex = null): array
    {
        abort_unless(is_array($arguments) && count($arguments) >= $min, 422);

        return $this->listArguments($arguments, $max, $booleanIndex);
    }

    // a link is not display text, shortening it would break it
    protected function toPlainText(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->toPlainText($value);

                continue;
            }

            if (is_string($value) && ! Str::isUrl($value)) {
                $values[$key] = Str::limit(trim(html_entity_decode(strip_tags($value))));
            }
        }

        return $values;
    }

    // a file carries a signed link to itself, so it leaves with its record only
    protected function visibleMedia(mixed $value, array &$seen = []): mixed
    {
        if (! resolve_static(MediaAccess::class, 'appliesToUser')) {
            return $value;
        }

        if ($value instanceof Media) {
            return resolve_static(MediaAccess::class, 'allows', ['media' => $value]) ? $value : null;
        }

        if ($value instanceof Model) {
            if (isset($seen[spl_object_id($value)])) {
                return $value;
            }

            $seen[spl_object_id($value)] = true;

            foreach ($value->getRelations() as $name => $related) {
                $value->setRelation($name, $this->visibleMedia($related, $seen));
            }

            return $value;
        }

        if ($value instanceof Enumerable && $value->first() instanceof Media) {
            return resolve_static(MediaAccess::class, 'filter', ['media' => $value])->values();
        }

        if ($value instanceof Enumerable) {
            return $value->map(function (mixed $item) use (&$seen): mixed {
                return $this->visibleMedia($item, $seen);
            });
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->visibleMedia($item, $seen);
            }
        }

        return $value;
    }

    protected function visibleOnly(Model $item, array $keys): array
    {
        $hidden = array_map(strtolower(...), array_merge($item->getHidden(), encrypted_attributes($item)));
        $keys = array_filter(
            $keys,
            fn (mixed $key): bool => is_string($key) && ! in_array(strtolower($key), $hidden, true)
        );

        $keys = array_filter($keys, function (string $key) use ($item): bool {
            if ($item->hasAttribute($key) || $this->isRelation($item, $key)) {
                return true;
            }

            abort_if(method_exists($item, $key), 422);

            return false;
        });

        return $this->visibleMedia(
            $item->only($item->getVisible() ? array_intersect($keys, $item->getVisible()) : $keys)
        );
    }
}
