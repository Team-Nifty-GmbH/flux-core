<?php

namespace FluxErp\Contracts;

use Closure;
use FluxErp\Printing\Printable;

interface OffersPrinting
{
    public static function registerPrintView(string $name, Closure|string $viewClass): void;

    public function getAvailableViews(): array;

    public function getDocumentTemplatePrintViews(): array;

    public function getEmailTemplateModelType(): ?string;

    public function getPrintViewLabel(string $printViewName): string;

    public function getPrintViewPermission(string $printViewName): string;

    public function getPrintViews(): array;

    public function ignorePrintPermissions(bool $ignore = true): static;

    public function print(): Printable;

    public function resolvePrintViews(): array;
}
