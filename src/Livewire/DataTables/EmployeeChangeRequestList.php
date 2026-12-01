<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Models\EmployeeChangeRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class EmployeeChangeRequestList extends BaseDataTable
{
    public array $enabledCols = [
        'created_at',
        'changed_fields',
        'state',
        'comment',
        'decided_at',
    ];

    protected string $model = EmployeeChangeRequest::class;

    protected function attributeLabel(string $attribute): string
    {
        return __(Str::headline(Str::chopEnd($attribute, '_id')));
    }

    protected function augmentItemArray(array &$itemArray, Model $item): void
    {
        $itemArray['changed_fields'] = collect(array_keys($item->data ?? []))
            ->map(fn (string $attribute): string => $this->attributeLabel($attribute))
            ->implode(', ');
    }
}
