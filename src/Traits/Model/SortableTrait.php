<?php

namespace FluxErp\Traits\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Spatie\EloquentSortable\SortableTrait as BaseSortableTrait;

trait SortableTrait
{
    use BaseSortableTrait {
        BaseSortableTrait::bootSortableTrait as bootParentSortableTrait;
    }

    protected bool $isSorted = false;

    protected bool $requiresSort = false;

    protected static function bootSortableTrait(): void
    {
        static::bootParentSortableTrait();

        static::saving(function (Model $model): void {
            $orderColumn = $model->determineOrderColumnName();

            if (($model->isDirty($orderColumn) || $model->getRequiresSort())
                && ! $model->getIsSorted()
                && $model->exists
            ) {
                $newPosition = $model->$orderColumn ?? $model->getHighestOrderNumber() + 1;
                $model->$orderColumn = $model->getRawOriginal($orderColumn);

                $model->moveToPosition($newPosition);
            }
        });

        static::deleting(function (Model $model): void {
            $orderColumn = $model->determineOrderColumnName();

            if (! $model->hasAttribute($orderColumn)) {
                $model->$orderColumn = $model->newModelQuery()->whereKey($model->getKey())->value($orderColumn);
            }
        });

        static::deleted(function (Model $model): void {
            $orderColumn = $model->determineOrderColumnName();
            $orderValue = $model->$orderColumn;

            if (! $orderColumn || ! $orderValue) {
                return;
            }

            $model->buildSortQuery()
                ->where($orderColumn, '>', $orderValue)
                ->decrement($orderColumn);
        });

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class))) {
            static::restored(function (Model $model): void {
                $orderColumn = $model->determineOrderColumnName();
                $orderValue = $model->$orderColumn;

                $model->buildSortQuery()
                    ->where($orderColumn, '>=', $orderValue)
                    ->whereKeyNot($model->getKey())
                    ->increment($orderColumn);
            });
        }
    }

    public function closeSortGaps(): Collection
    {
        $orderColumnName = $this->determineOrderColumnName();

        $sortNumbers = static::buildSortQuery()
            ->orderBy($orderColumnName)
            ->orderBy($this->getKeyName())
            ->pluck($orderColumnName, $this->getKeyName());

        foreach ($sortNumbers->keys() as $index => $key) {
            if ((int) $sortNumbers[$key] !== $index + 1) {
                static::buildSortQuery()
                    ->whereKey($key)
                    ->update([$orderColumnName => $index + 1]);
            }
        }

        if ($this->exists && $sortNumbers->has($this->getKey())) {
            $this->setAttribute($orderColumnName, $sortNumbers->keys()->search($this->getKey()) + 1);
            $this->syncOriginalAttribute($orderColumnName);
        }

        return $sortNumbers;
    }

    public function getIsSorted(): bool
    {
        return $this->isSorted;
    }

    public function getRequiresSort(): bool
    {
        return $this->requiresSort;
    }

    public function moveToPosition(int $newPosition): static
    {
        $this->setIsSorted();

        $orderColumnName = $this->determineOrderColumnName();

        $sortNumbers = $this->closeSortGaps();

        $exists = $sortNumbers->has($this->getKey());
        $maxOrder = $sortNumbers->count();

        // Get current position (for existing records) or max+1 (for new records)
        $currentOrder = $exists
            ? $sortNumbers->keys()->search($this->getKey()) + 1
            : $maxOrder + 1;

        // Ensure the new position is valid (between 1 and max, max+1 for new records)
        $newPosition = max(1, min($newPosition, $exists ? $maxOrder : $maxOrder + 1));

        if (! $exists) {
            // For new records: make space at the target position
            static::buildSortQuery()
                ->where($orderColumnName, '>=', $newPosition)
                ->increment($orderColumnName);
        } else {
            // For existing records: handle reordering
            if ($newPosition < $currentOrder) {
                // Moving up: shift items in between down
                static::buildSortQuery()
                    ->whereKeyNot($this->getKey())
                    ->whereBetween($orderColumnName, [$newPosition, $currentOrder - 1])
                    ->increment($orderColumnName);
            } elseif ($newPosition > $currentOrder) {
                // Moving down: shift items in between up
                static::buildSortQuery()
                    ->whereKeyNot($this->getKey())
                    ->whereBetween($orderColumnName, [$currentOrder + 1, $newPosition])
                    ->decrement($orderColumnName);
            }
        }

        // Set the model's order column to the new position
        $this->$orderColumnName = $newPosition;
        $this->save();

        return $this;
    }

    public function sortOnSave(): static
    {
        $this->requiresSort = true;

        return $this;
    }

    protected function setIsSorted(bool $isSorted = true): static
    {
        $this->isSorted = $isSorted;

        return $this;
    }
}
