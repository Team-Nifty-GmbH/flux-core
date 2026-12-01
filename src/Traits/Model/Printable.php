<?php

namespace FluxErp\Traits\Model;

use Closure;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Models\Token;
use FluxErp\View\Printing\DocumentTemplate\DocumentTemplateView;
use FluxErp\View\Printing\DocumentTemplate\SignableDocumentTemplateView;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

trait Printable
{
    public static array $registeredPrintViews = [];

    protected bool $ignoresPrintPermissions = false;

    public static function registerPrintView(string $name, Closure|string $viewClass): void
    {
        static::$registeredPrintViews[$name] = $viewClass;
    }

    public function getAvailableViews(): array
    {
        return array_keys(array_merge($this->getPrintViews(), static::$registeredPrintViews));
    }

    public function getDocumentTemplatePrintViews(): array
    {
        return resolve_static(DocumentTemplate::class, 'printTemplates')
            ->where('model_type', $this->getMorphClass())
            ->where('is_active', true)
            ->mapWithKeys(fn (DocumentTemplate $template) => [
                $template->printViewName() => $template->is_signable
                    ? SignableDocumentTemplateView::class
                    : DocumentTemplateView::class,
            ])
            ->all();
    }

    public function getPrintViewLabel(string $printViewName): string
    {
        $viewClass = data_get(
            array_merge(
                $this->getPrintViews(),
                static::$registeredPrintViews,
                $this->getDocumentTemplatePrintViews()
            ),
            $printViewName
        );

        return is_string($viewClass)
            ? resolve_static($viewClass, 'getLabel', ['printViewName' => $printViewName])
            : __($printViewName);
    }

    public function getPrintViewPermission(string $printViewName): string
    {
        return print_view_to_permission(
            str_starts_with($printViewName, 'document-template-')
                ? 'document-template'
                : $printViewName,
            $this->getMorphClass()
        );
    }

    public function getPrintViews(): array
    {
        return [];
    }

    public function ignorePrintPermissions(bool $ignore = true): static
    {
        $this->ignoresPrintPermissions = $ignore;

        return $this;
    }

    public function print(): \FluxErp\Printing\Printable
    {
        return new \FluxErp\Printing\Printable($this);
    }

    public function resolvePrintViews(): array
    {
        $user = Auth::user();

        $printViews = array_filter(
            array_merge(
                $this->getPrintViews(),
                static::$registeredPrintViews,
                $this->getDocumentTemplatePrintViews()
            ),
            function (string|int $key) use ($user) {
                if ($this->ignoresPrintPermissions || $user?->hasRole('Super Admin')) {
                    return true;
                }

                try {
                    return $user
                        ?->hasPermissionTo($this->getPrintViewPermission($key))
                        ?? true;
                } catch (PermissionDoesNotExist) {
                    return ! $user instanceof Token
                        && ! array_key_exists($key, $this->getDocumentTemplatePrintViews());
                }
            },
            ARRAY_FILTER_USE_KEY
        );

        foreach ($printViews as $name => $view) {
            if (is_string($view)) {
                continue;
            }

            if ($view instanceof Closure) {
                $resolvedClosure = $view($this);
                $printViews[$name] = $resolvedClosure ?: null;
            }
        }

        return array_filter($printViews);
    }
}
