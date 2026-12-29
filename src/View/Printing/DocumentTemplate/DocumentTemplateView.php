<?php

namespace FluxErp\View\Printing\DocumentTemplate;

use FluxErp\Models\DocumentTemplate;
use FluxErp\View\Printing\PrintableView;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

class DocumentTemplateView extends PrintableView
{
    protected bool $embedSignature = false;

    protected ?DocumentTemplate $template = null;

    public function __construct(public Model $model) {}

    public static function getLabel(string $printViewName): string
    {
        return resolve_static(DocumentTemplate::class, 'printTemplates')
            ->get(Str::after($printViewName, 'document-template-'))
            ?->name ?? parent::getLabel($printViewName);
    }

    public function render(): View|Factory
    {
        return view('print::document-template.document-template', [
            'model' => $this->model,
            'body' => render_editor_blade(
                $this->getTemplate()->html_body,
                [
                    Str::camel($this->model->getMorphClass()) => $this->model,
                    'model' => $this->model,
                ]
            ),
        ]);
    }

    public function embedSignature(bool $embedSignature = true): static
    {
        $this->embedSignature = $embedSignature;

        return $this;
    }

    public function getFileName(): string
    {
        return Str::of($this->getSubject())
            ->slug()
            ->toString();
    }

    public function getModel(): Model
    {
        return $this->model;
    }

    public function getSubject(): string
    {
        $label = method_exists($this->model, 'getLabel')
            ? $this->model->getLabel()
            : '';

        return trim($this->getTemplate()->name . ' ' . $label);
    }

    public function getTemplate(): DocumentTemplate
    {
        if (is_null($this->printViewName)) {
            throw new LogicException('A document template view needs its print view name.');
        }

        return $this->template ??= resolve_static(DocumentTemplate::class, 'query')
            ->whereKey(Str::after($this->printViewName, 'document-template-'))
            ->where('model_type', $this->model->getMorphClass())
            ->firstOrFail();
    }

    protected function embedsSignature(): bool
    {
        return $this->embedSignature;
    }

    protected function getCollectionName(): string
    {
        return 'documents';
    }
}
