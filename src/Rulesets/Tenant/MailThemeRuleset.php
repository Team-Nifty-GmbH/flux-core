<?php

namespace FluxErp\Rulesets\Tenant;

use FluxErp\Rulesets\FluxRuleset;

class MailThemeRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'mail_theme' => 'array|nullable',
            'mail_theme.primary_color' => 'nullable|hex_color',
            'mail_theme.accent_color' => 'nullable|hex_color',
            'mail_theme.background_color' => 'nullable|hex_color',
            'mail_theme.panel_color' => 'nullable|hex_color',
            'mail_theme.border_color' => 'nullable|hex_color',
            'mail_theme.text_color' => 'nullable|hex_color',
            'mail_theme.heading_font' => [
                'nullable',
                'string',
                'max:255',
                'regex:/^[\pL\pN ,\'"-]+$/u',
            ],
            'mail_theme.body_font' => [
                'nullable',
                'string',
                'max:255',
                'regex:/^[\pL\pN ,\'"-]+$/u',
            ],
            'mail_theme.footer_text' => 'nullable|string|max:1000',
        ];
    }
}
