<?php

namespace FluxErp\Livewire\Employee;

use FluxErp\Contracts\OffersPrinting;
use FluxErp\Livewire\Support\FolderTree;
use FluxErp\Models\Employee;
use FluxErp\Support\Auth\PermissionSet;
use FluxErp\Traits\Livewire\CreatesDocuments;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

class Attachments extends FolderTree
{
    use CreatesDocuments;

    protected string $modelType = Employee::class;

    public function render(): View|Factory|Application
    {
        return view(
            'flux::livewire.employee.attachments',
            array_merge(
                parent::render()->getData(),
                ['hasPrintLayouts' => (bool) $this->getPrintLayouts()]
            )
        );
    }

    public function createDocuments(): void
    {
        abort_unless(
            PermissionSet::make()->allows(route_to_permission('human-resources.employees.id', false)),
            403
        );

        $this->createDocumentFromItems(
            resolve_static(Employee::class, 'query')->whereKey($this->modelId)->firstOrFail()
        );

        $this->mediaTree = $this->getTree();
    }

    protected function getPrintLayouts(): array
    {
        return resolve_static(Employee::class, 'query')
            ->whereKey($this->modelId)
            ->first()
            ?->resolvePrintViews() ?? [];
    }

    protected function getTo(OffersPrinting $item, array $documents): array
    {
        return array_filter([$item->email]);
    }
}
