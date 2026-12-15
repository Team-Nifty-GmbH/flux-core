<?php

namespace FluxErp\Support\Html;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class RichTextSanitizer
{
    public static function sanitize(?string $html): ?string
    {
        if (is_null($html)) {
            return null;
        }

        $sanitized = strtr(
            new HtmlSanitizer(
                new HtmlSanitizerConfig()
                    ->allowSafeElements()
                    ->allowRelativeLinks()
                    ->allowRelativeMedias()
                    ->dropAttribute('id', '*')
                    ->allowAttribute('class', '*')
                    ->allowAttribute('style', '*')
                    ->allowAttribute('target', 'a')
                    ->allowAttribute('rel', 'a')
                    ->allowAttribute('colwidth', ['td', 'th'])
                    ->allowAttribute('data-type', ['a', 'span'])
                    ->allowAttribute('data-id', ['a', 'span'])
                    ->allowAttribute('data-label', ['a', 'span'])
                    ->allowAttribute('data-value', 'span')
                    ->allowAttribute('data-mention-suggestion-char', ['a', 'span'])
                    ->allowAttribute('data-mention-type', ['a', 'span'])
                    ->allowAttribute('data-mention-state', ['a', 'span'])
                    ->withAttributeSanitizer(app(EditorAttributeSanitizer::class))
                    ->withMaxInputLength(-1)
            )
                ->sanitize($html),
            ['&#43;' => '+', '&#61;' => '=', '&#64;' => '@', '&#96;' => '`']
        );

        // Quotes are harmless in text, only an attribute value needs them encoded. Every attribute value
        // leaves the sanitizer with < and > encoded, so everything between tags is text.
        return preg_replace_callback(
            '/[^<>]+(?=<|$)/',
            fn (array $text): string => strtr($text[0], ['&#34;' => '"', '&#039;' => '\'']),
            $sanitized
        );
    }
}
