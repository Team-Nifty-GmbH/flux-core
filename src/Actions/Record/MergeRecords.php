<?php

namespace FluxErp\Actions\Record;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Activity;
use FluxErp\Rulesets\Record\MergeRecordsRuleset;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ReflectionException;
use ReflectionMethod;
use Spatie\Activitylog\Enums\ActivityEvent;
use Spatie\Activitylog\Support\ActivityLogStatus;
use Spatie\Activitylog\Support\CauserResolver;
use TeamNiftyGmbH\DataTable\Helpers\RelationFinder;

class MergeRecords extends FluxAction
{
    use DetectsConcurrencyErrors;

    public static function models(): array
    {
        return [];
    }

    public static function protectedColumns(Model $model): array
    {
        return array_values(array_unique(array_merge(
            $model->getHidden(),
            array_keys(array_filter(
                $model->getCasts(),
                fn (mixed $cast) => is_string($cast)
                    && ($cast === 'hashed' || str_contains(Str::lower($cast), 'encrypted'))
            ))
        )));
    }

    protected function getRulesets(): string|array
    {
        return MergeRecordsRuleset::class;
    }

    public function performAction(): Model
    {
        $mainRecord = morph_to($this->getData('model_type'), $this->getData('main_record.id'));

        $columns = array_filter(
            Schema::getColumnListing($mainRecord->getTable()),
            fn ($column) => ! in_array(
                $column,
                [
                    'id',
                    'uuid',
                    'created_at',
                    'created_by',
                    'updated_at',
                    'updated_by',
                    'deleted_at',
                    'deleted_by',
                ]
            )
        );

        // Filter the columns so that no column is used multiple times
        $columns = array_diff($columns, $this->getData('main_record.columns') ?? []);

        foreach ($mergeRecords = $this->getData('merge_records') as $index => $mergeRecord) {
            if (blank($columns)) {
                $mergeRecords[$index]['columns'] = [];

                continue;
            }

            $mergeRecords[$index]['columns'] = array_intersect(
                $columns,
                data_get($mergeRecord, 'columns') ?? []
            );

            $columns = array_diff($columns, data_get($mergeRecords, $index . '.columns') ?? []);
        }

        // If a column is not given in any other record, use the value from the main record
        $this->data['main_record']['columns'] = array_merge(
            $this->getData('main_record.columns') ?? [],
            $columns
        );

        // Move related records to the main record depending on the respective relation
        $relations = RelationFinder::forModel($mainRecord)
            ->filter(function ($relation) {
                return in_array(
                    $relation->type,
                    [
                        BelongsToMany::class,
                        HasOne::class,
                        HasMany::class,
                        MorphOne::class,
                        MorphMany::class,
                        MorphToMany::class,
                    ]
                );
            });

        // Update the main record with the values from the merge records (if any)
        foreach ($mergeRecords as $mergeRecord) {
            if (blank(data_get($mergeRecord, 'columns'))) {
                continue;
            }

            $recordQuery = morph_to($this->getData('model_type'), $mergeRecord['id'], true);
            $values = $recordQuery
                ->select(data_get($mergeRecord, 'columns'))
                ->first()
                ?->toArray();

            $mainRecord->fill($values);
        }

        $mainRecord->save();

        foreach ($relations as $relationItem) {
            try {
                $method = new ReflectionMethod($mainRecord, $relationItem->name);
                $relation = $method->invoke($mainRecord);

                // On MorphOne and HasOne relations if it is not from the main record,
                // it must be updated accordingly, and the related record from the main record must be deleted.
                // For now, related records from these relations are not replaced to avoid data loss.
                switch (true) {
                    case $relation instanceof HasOne:
                    case $relation instanceof HasMany:
                    case $relation instanceof MorphOne:
                    case $relation instanceof MorphMany:
                        in_array($relation->getQualifiedForeignKeyName(), $this->foreignKeysMovableByQuery())
                            ? $this->moveByQuery($relation, $mainRecord)
                            : $this->moveModelByModel($relation, $mainRecord);
                        break;
                    case $relation instanceof BelongsToMany:
                        if ($relation->getParentKeyName() !== $mainRecord->getKeyName()) {
                            break;
                        }

                        // If the relation has pivot columns, we assume that duplicate entries are allowed
                        $pivotColumns = $relation->getPivotColumns();
                        $columns = array_merge(
                            [
                                $relation->getForeignPivotKeyName(),
                                $relation->getRelatedPivotKeyName(),
                            ],
                            $relation instanceof MorphToMany ? [$relation->getMorphType()] : [],
                            $pivotColumns
                        );
                        $wheres = array_filter(
                            $relation->toBase()->wheres,
                            fn (array $where) => str_starts_with(
                                data_get($where, 'column') ?? '',
                                $relation->getTable() . '.'
                            )
                                && data_get($where, 'column') !== $relation->getQualifiedForeignPivotKeyName()
                        );

                        $existingRelatedIds = $relation->newPivotStatement()
                            ->where($relation->getQualifiedForeignPivotKeyName(), $mainRecord->getKey())
                            ->when($wheres, fn (Builder $query) => $this->addWheresToQuery($query, $wheres))
                            ->when(
                                $relation instanceof MorphToMany && $relation->getInverse() === false,
                                fn (Builder $query) => $query->where(
                                    $relation->getQualifiedMorphTypeName(),
                                    $mainRecord->getMorphClass()
                                )
                            )
                            ->pluck($relation->getQualifiedRelatedPivotKeyName())
                            ->unique()
                            ->toArray();

                        $relation->newPivotStatement()
                            ->insertUsing(
                                $columns,
                                $relation->newPivotStatement()
                                    ->select(array_merge(
                                        [DB::raw($mainRecord->getKey())],
                                        array_diff($columns, [$relation->getForeignPivotKeyName()])
                                    ))
                                    ->when(
                                        $relation instanceof MorphToMany && $relation->getInverse() === false,
                                        fn ($query) => $query->where(
                                            $relation->getQualifiedMorphTypeName(),
                                            $mainRecord->getMorphClass()
                                        )
                                    )
                                    ->whereIn(
                                        $relation->getQualifiedForeignPivotKeyName(),
                                        $this->getData('merge_records.*.id')
                                    )
                                    ->when($wheres, fn (Builder $query) => $this->addWheresToQuery($query, $wheres))
                                    ->when(
                                        ! $pivotColumns,
                                        fn (Builder $query) => $query
                                            ->whereNotIn(
                                                $relation->getQualifiedRelatedPivotKeyName(),
                                                $existingRelatedIds
                                            )
                                            ->groupBy(array_merge(
                                                [$relation->getRelatedPivotKeyName()],
                                                $relation instanceof MorphToMany ? [$relation->getMorphType()] : [],
                                            ))
                                    )
                            );
                        break;
                }
            } catch (ReflectionException) {
                continue;
            } catch (QueryException $e) {
                if ($this->causedByConcurrencyError($e)) {
                    throw $e;
                }

                throw $this->moveFailed(
                    $e,
                    $relationItem->name,
                    $relation instanceof BelongsToMany ? null : $this->relatedRecords($relation)
                );
            }
        }

        // A soft delete still hands flags over to the records left behind, so everything else moves afterwards.
        // A hard delete would take the records down with a cascading foreign key, so they have to move first.
        if ($mainRecord::isSoftDeletable()) {
            $this->deleteMergeRecords();
            $this->moveReferencingRecords($mainRecord);
        } else {
            $this->moveReferencingRecords($mainRecord);
            $this->deleteMergeRecords();
        }

        return $mainRecord->withoutRelations()->refresh();
    }

    protected function addWheresToQuery(Builder $query, array $wheres): void
    {
        foreach ($wheres as $where) {
            $type = Arr::pull($where, 'type');

            switch ($type) {
                case 'Basic':
                    $query->where(...$where);
                    break;
                case 'Null':
                case 'NotNull':
                    $query->whereNull(...array_merge($where, ['not' => $type === 'NotNull']));
                    break;
                case 'In':
                case 'NotIn':
                    $query->whereIn(...array_merge($where, ['not' => $type === 'NotIn']));
                    break;
                case 'InRaw':
                case 'NotInRaw':
                    $query->whereIntegerInRaw(
                        ...array_merge($where, ['not' => $type === 'NotInRaw'])
                    );
                    break;
                case 'Column':
                    $query->whereColumn(...$where);
                    break;
                case 'betweenColumns':
                    $query->whereBetweenColumns(...$where);
                    break;
                case 'Like':
                    $query->whereLike(...$where);
                    break;
                default:
                    break;
            }
        }
    }

    protected function deleteMergeRecords(): void
    {
        resolve_static(morphed_model($this->getData('model_type')), 'query')
            ->whereKey($this->getData('merge_records.*.id'))
            ->get()
            ->each(fn (Model $model) => $model->delete());
    }

    protected function foreignKeysMovableByQuery(): array
    {
        return [
            'contacts.record_origin_id',
            'leads.record_origin_id',
            'orders.order_type_id',
        ];
    }

    protected function logMovedRecords(Model $related, Collection $rows, string $foreignKey, int $mainRecordId): void
    {
        if (! method_exists($related, 'getActivitylogOptions') || app(ActivityLogStatus::class)->disabled()) {
            return;
        }

        $causer = app(CauserResolver::class)->resolve();
        $logName = $related->getActivitylogOptions()->logName;
        $now = now();

        resolve_static(Activity::class, 'query')
            ->insert(
                $rows
                    ->map(fn (object $row) => [
                        'log_name' => $logName,
                        'description' => ActivityEvent::Updated->value,
                        'subject_type' => $related->getMorphClass(),
                        'subject_id' => data_get($row, $related->getKeyName()),
                        'event' => ActivityEvent::Updated->value,
                        'causer_type' => $causer?->getMorphClass(),
                        'causer_id' => $causer?->getKey(),
                        'attribute_changes' => json_encode([
                            'attributes' => [$foreignKey => $mainRecordId],
                            'old' => [$foreignKey => data_get($row, $foreignKey)],
                        ]),
                        'properties' => '[]',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->all()
            );
    }

    protected function moveByQuery(Relation $relation, Model $mainRecord): void
    {
        $this->moveRowsByQuery(
            $this->relatedRecords($relation),
            $relation->getForeignKeyName(),
            $mainRecord
        );
    }

    /**
     * Not every model that points at the merged record is known to it as a relation: a package often only
     * declares the belongs to on its own side. Those records would stay behind on a deleted record.
     */
    protected function moveReferencingRecords(Model $mainRecord): void
    {
        foreach (array_unique(Relation::morphMap()) as $class) {
            $referencing = app($class);

            if ($referencing instanceof Pivot
                || $referencing->getConnection()->getName() !== $mainRecord->getConnection()->getName()
            ) {
                continue;
            }

            RelationFinder::forModel($referencing)
                ->filter(fn ($relation) => is_a($relation->type, BelongsTo::class, true)
                    && ! is_a($relation->type, MorphTo::class, true)
                )
                ->map(fn ($relation) => $referencing->{$relation->name}())
                ->filter(fn (BelongsTo $relation) => $relation->getRelated()->getTable() === $mainRecord->getTable()
                    && $relation->getOwnerKeyName() === $mainRecord->getKeyName()
                )
                ->map(fn (BelongsTo $relation) => $relation->getForeignKeyName())
                ->unique()
                ->filter(fn (string $foreignKey) => $foreignKey !== $referencing->getKeyName()
                    && Schema::connection($referencing->getConnectionName())
                        ->hasColumn($referencing->getTable(), $foreignKey)
                )
                ->each(function (string $foreignKey) use ($referencing, $mainRecord): void {
                    $records = $referencing->newQueryWithoutScopes()
                        ->when(
                            $referencing::isSoftDeletable(),
                            fn (EloquentBuilder $query) => $query->whereNull($referencing->getDeletedAtColumn())
                        )
                        ->whereIn($foreignKey, $this->getData('merge_records.*.id'));

                    try {
                        $this->moveRowsByQuery($records->clone(), $foreignKey, $mainRecord);
                    } catch (QueryException $e) {
                        if ($this->causedByConcurrencyError($e)) {
                            throw $e;
                        }

                        throw $this->moveFailed($e, $foreignKey, $records);
                    }
                });
        }
    }

    protected function moveRowsByQuery(EloquentBuilder $query, string $foreignKey, Model $mainRecord): void
    {
        $related = $query->getModel();
        $keyName = $related->getKeyName();

        $query
            ->toBase()
            ->select([$keyName, $foreignKey])
            ->chunkById(
                100,
                function (Collection $rows) use ($related, $keyName, $foreignKey, $mainRecord): void {
                    $keys = $rows->pluck($keyName)->all();

                    $related->newQueryWithoutScopes()
                        ->whereKey($keys)
                        ->update(array_merge(
                            $related->usesTimestamps()
                                ? $related->newInstance()
                                    ->setUpdatedAt($related->freshTimestamp())
                                    ->getDirty()
                                : [],
                            [$foreignKey => $mainRecord->getKey()]
                        ));

                    $this->logMovedRecords($related, $rows, $foreignKey, $mainRecord->getKey());

                    if (method_exists($related, 'searchable')) {
                        $related->newQuery()
                            ->whereKey($keys)
                            ->get()
                            ->filter(fn (Model $model) => $model->shouldBeSearchable())
                            ->searchable();
                    }
                },
                $keyName
            );
    }

    /**
     * Names the records that stand in the way, so a person knows what to clear up before trying again.
     */
    protected function moveFailed(QueryException $e, string $key, ?EloquentBuilder $records): ValidationException
    {
        report($e);

        $keys = $records?->clone()
            ->orderBy($records->getModel()->getQualifiedKeyName())
            ->limit(10)
            ->pluck($records->getModel()->getQualifiedKeyName());

        if (blank($keys)) {
            return ValidationException::withMessages([
                $key => [__('Related records could not be moved, nothing was merged.')],
            ]);
        }

        $replace = [
            'model' => __(Str::headline(class_basename($records->getModel()))),
            'ids' => $keys->implode(', '),
        ];

        return ValidationException::withMessages([
            $key => [
                $e instanceof UniqueConstraintViolationException
                    ? __(':model :ids could not be moved because the kept record already has its own, nothing was merged.', $replace)
                    : __(':model :ids could not be moved, nothing was merged.', $replace),
            ],
        ]);
    }

    protected function moveModelByModel(Relation $relation, Model $mainRecord): void
    {
        Model::withoutBroadcasting(
            fn () => $this->relatedRecords($relation)
                ->chunkById(
                    100,
                    fn (Collection $models) => $models->each(
                        fn (Model $model) => $model
                            ->fill([$relation->getForeignKeyName() => $mainRecord->getKey()])
                            ->save()
                    )
                )
        );
    }

    protected function relatedRecords(Relation $relation): EloquentBuilder
    {
        return $relation->getRelated()
            ->newQuery()
            ->when(
                $relation instanceof MorphOne || $relation instanceof MorphMany,
                fn (EloquentBuilder $query) => $query->where(
                    $relation->getQualifiedMorphType(),
                    $relation->getParent()->getMorphClass()
                )
            )
            ->whereIn($relation->getQualifiedForeignKeyName(), $this->getData('merge_records.*.id'));
    }

    protected function validateData(): void
    {
        parent::validateData();

        // Validate duplicate columns over all records (main record and merge records)
        $columns = array_merge(
            $this->getData('main_record.columns') ?? [],
            Arr::flatten($this->getData('merge_records.*.columns') ?? [])
        );

        if (count($columns) !== count(array_unique($columns))) {
            throw ValidationException::withMessages([
                'columns' => ['The given columns must be unique.'],
            ]);
        }

        // Validate that no column is given whose value must stay with its record
        if (array_intersect(
            $columns,
            static::protectedColumns(app(morphed_model($this->getData('model_type'))))
        )) {
            throw ValidationException::withMessages([
                'columns' => ['The given columns must not be merged.'],
            ]);
        }

        // Validate that the main record is not in the merge records
        if (in_array(
            $this->getData('main_record.id'),
            Arr::flatten($this->getData('merge_records.*.id'))
        )) {
            throw ValidationException::withMessages([
                'main_record' => [
                    'The main record must not be in the merge records.',
                ],
            ]);
        }

        // Validate morphTo relations to ensure that the foreign key and morph type are from the same record
        $model = morphed_model($this->getData('model_type'));

        $morphTos = RelationFinder::forModel($model)
            ->filter(function ($relation) {
                return $relation->type === MorphTo::class;
            });

        $keyedColumns = array_filter(
            Arr::dot($this->getData()),
            fn ($item) => str_contains($item, 'columns'),
            ARRAY_FILTER_USE_KEY
        );

        foreach ($morphTos as $morphTo) {
            try {
                $method = new ReflectionMethod($model, $morphTo->name);
                $relation = $method->invoke($model);
            } catch (ReflectionException) {
                continue;
            }

            $foreignKey = array_search(
                $relation->getForeignKeyName(),
                $keyedColumns
            );
            $morphType = array_search(
                $relation->getMorphType(),
                $keyedColumns
            );

            if (
                ($foreignKey !== false xor $morphType !== false)
                || (Str::beforeLast((string) $foreignKey, '.')
                    !== Str::beforeLast((string) $morphType, '.'))
            ) {
                throw ValidationException::withMessages([
                    'columns' => [
                        __(
                            '\':foreignKey\' and \':morphType\' must be from the same record.',
                            [
                                'foreignKey' => $relation->getForeignKeyName(),
                                'morphType' => $relation->getMorphType(),
                            ]
                        ),
                    ],
                ]);
            }
        }
    }
}
