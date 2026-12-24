<?php

namespace FluxErp\Mail;

use FluxErp\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Mail\Markdown;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

class TenantMarkdown extends Markdown
{
    public function render($view, array $data = [], $inliner = null)
    {
        $tenant = $this->resolveTenant($data);
        $previousTenant = $this->view->shared('mailTenant');
        $this->view->share('mailTenant', $tenant);

        try {
            return parent::render($view, $data, $inliner ?? $this->themedInliner($tenant));
        } finally {
            $this->view->share('mailTenant', $previousTenant);
        }
    }

    protected function resolveTenant(array $data): ?Tenant
    {
        $tenant = data_get($data, 'tenant');

        if ($tenant instanceof Tenant) {
            return $tenant;
        }

        foreach ($data as $value) {
            if ($value instanceof Model
                && method_exists($value, 'tenant')
                && $value->tenant() instanceof BelongsTo
                && $value->tenant instanceof Tenant
            ) {
                return $value->tenant;
            }
        }

        return resolve_static(Tenant::class, 'default');
    }

    protected function themedInliner(?Tenant $tenant): CssToInlineStyles
    {
        $theme = array_filter($tenant?->mail_theme ?? []);
        $css = $theme ? $this->view->make('flux::mail.theme', ['theme' => $theme])->render() : '';

        return new class($css) extends CssToInlineStyles
        {
            public function __construct(protected string $themeCss)
            {
                parent::__construct();
            }

            public function convert($html, $css = null): string
            {
                return parent::convert($html, $css . $this->themeCss);
            }
        };
    }
}
