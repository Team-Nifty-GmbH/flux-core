<div class="flex flex-col gap-4">
    <div class="text-sm text-gray-500 dark:text-gray-400">
        {{ __('Empty fields keep the default mail design.') }}
    </div>
    <div class="grid grid-cols-2 gap-x-4 gap-y-2 md:grid-cols-3">
        <x-color
            :label="__('Primary Color')"
            :hint="__('Buttons, links and header')"
            wire:model="tenant.mail_theme.primary_color"
        />
        <x-color
            :label="__('Accent Color')"
            :hint="__('Highlighted boxes')"
            wire:model="tenant.mail_theme.accent_color"
        />
        <x-color
            :label="__('Background Color')"
            wire:model="tenant.mail_theme.background_color"
        />
        <x-color
            :label="__('Card Color')"
            wire:model="tenant.mail_theme.panel_color"
        />
        <x-color
            :label="__('Line Color')"
            wire:model="tenant.mail_theme.border_color"
        />
        <x-color
            :label="__('Text Color')"
            wire:model="tenant.mail_theme.text_color"
        />
    </div>
    <div class="grid grid-cols-2 gap-x-4 gap-y-2">
        <x-input
            :label="__('Heading Font')"
            placeholder="Georgia, 'Times New Roman', serif"
            :hint="__('Fonts installed on the reader\'s device, the first available one is used')"
            wire:model="tenant.mail_theme.heading_font"
        />
        <x-input
            :label="__('Body Font')"
            placeholder="Arial, Helvetica, sans-serif"
            wire:model="tenant.mail_theme.body_font"
        />
    </div>
    <x-textarea
        :label="__('Footer Text')"
        :hint="__('Markdown links like [example.com](https://example.com) are allowed')"
        wire:model="tenant.mail_theme.footer_text"
    />
</div>
