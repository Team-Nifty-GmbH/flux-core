<?php

namespace FluxErp\Support\Editor;

use FluxErp\Support\Enums\FluxEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use UnitEnum;

/**
 * Decides whether a text template may be rendered. It reads the PHP the template compiles to, so what is
 * checked is what would run.
 */
class TemplateGuard
{
    /**
     * What an expression can end with. An opening bracket right after it calls whatever the expression returns.
     */
    protected const array CALLABLE_ENDINGS = [
        T_VARIABLE, T_CONSTANT_ENCAPSED_STRING, T_END_HEREDOC, ')', ']', '}', '"',
    ];

    /**
     * Methods that call what they are given. They only take an arrow function written in the template.
     */
    protected const array CALLBACK_METHODS = [
        'chunkwhile', 'each', 'eachspread', 'filter', 'first', 'flatmap', 'last', 'map', 'mapspread',
        'maptogroups', 'mapwithkeys', 'reduce', 'reducespread', 'reject', 'sort', 'transform',
    ];

    /**
     * Methods that call a later argument, create what they are given or register code.
     */
    protected const string FORBIDDEN_METHODS = '/^(__|when|unless|pipe|(ordered)?chunk(by|map|$)|eachbyid'
        . '|(addfilter|foreach|genericmacro|macro|mixin|prependfilter|tap)$)|(into|using)$/';

    /**
     * Static methods that change how the class behaves for everything that runs afterwards.
     */
    protected const string FORBIDDEN_STATIC_METHODS = '/^(add|automatically|boot|clear|flush|freeze|handle|observe'
        . '|prevent|register|reguard|reset|set|should|unguard|unset|use)(?=[A-Z]|$)/';

    protected const array FORBIDDEN_TOKENS = [
        T_CLASS, T_CONST, T_DECLARE, T_DOLLAR_OPEN_CURLY_BRACES, T_ENUM, T_EVAL, T_EXIT, T_FUNCTION, T_GLOBAL,
        T_GOTO, T_HALT_COMPILER, T_INCLUDE, T_INCLUDE_ONCE, T_INTERFACE, T_NAME_RELATIVE, T_NAMESPACE, T_NEW,
        T_OBJECT_CAST, T_REQUIRE, T_REQUIRE_ONCE, T_TRAIT, T_USE,
    ];

    /**
     * What the loop directives of Blade compile to.
     */
    protected const array LOOP_METHODS = ['addloop', 'getlastloop', 'incrementloopindices', 'poploop'];

    /**
     * Livewire wraps conditions and loops of every compiled template in calls to these.
     */
    protected const array LIVEWIRE_METHODS = [
        'Livewire\\Mechanisms\\ExtendBlade\\ExtendBlade' => ['isrenderinglivewirecomponent'],
        'Livewire\\Features\\SupportCompiledWireKeys\\SupportCompiledWireKeys' => [
            'closeloop', 'endloop', 'openloop', 'startloop', 'startloopiteration',
        ],
    ];

    protected const array NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    /**
     * Methods that call an array such as [class, method] when they get one as their first argument.
     */
    protected const array RETRIEVER_METHODS = [
        'average', 'avg', 'contains', 'containsstrict', 'countby', 'doesntcontain', 'duplicates', 'every',
        'groupby', 'implode', 'keyby', 'max', 'min', 'partition', 'percentage', 'search', 'skipuntil',
        'skipwhile', 'sole', 'some', 'sortby', 'sortbydesc', 'sum', 'takeuntil', 'takewhile', 'unique', 'until',
    ];

    /**
     * @var array<int, class-string>
     */
    protected static array $classes = [
        Carbon::class,
        \Carbon\Carbon::class,
        Number::class,
        Str::class,
    ];

    /**
     * @var array<int, string>
     */
    protected static array $functions = [
        '__', 'abs', 'array_key_exists', 'array_key_first', 'array_keys', 'array_slice', 'array_sum',
        'array_unique', 'array_values', 'asset', 'auth', 'bcabs', 'bcadd', 'bcceil', 'bccomp', 'bcdiv', 'bcfloor',
        'bcmul', 'bcround', 'bcsub', 'blank', 'ceil', 'count', 'data_get', 'date', 'diff_percentage', 'discount',
        'e', 'explode', 'filled', 'floatval', 'floor', 'format_money', 'gross_to_net', 'htmlspecialchars',
        'implode', 'in_array', 'intval', 'is_array', 'is_null', 'is_numeric', 'is_string', 'json_encode',
        'lcfirst', 'ltrim', 'max', 'mb_strlen', 'mb_strtolower', 'mb_strtoupper', 'mb_substr', 'min',
        'net_to_gross', 'nl2br', 'now', 'number_format', 'preg_replace', 'round', 'route', 'rtrim', 'sprintf',
        'str_contains', 'str_ends_with', 'str_pad', 'str_repeat', 'str_replace', 'str_starts_with', 'strip_tags',
        'strlen', 'strtolower', 'strtotime', 'strtoupper', 'strval', 'substr', 'time', 'today', 'trans_choice',
        'trim', 'ucfirst', 'ucwords',
    ];

    /**
     * Classes a template may call statically, on top of models, enums and the classes of the application.
     *
     * @param  array<int, class-string>  $classes
     */
    public static function allowClasses(array $classes): void
    {
        static::$classes = array_values(array_unique(array_merge(static::$classes, $classes)));
    }

    /**
     * @param  array<int, string>  $functions
     */
    public static function allowFunctions(array $functions): void
    {
        static::$functions = array_values(array_unique(
            array_merge(static::$functions, array_map('strtolower', $functions))
        ));
    }

    /**
     * @param  array<int, string>  $registered  Echo statements of registered variables, their expressions are left out
     *
     * @throws InvalidArgumentException
     */
    public static function assertSafe(string $template, array $registered = []): void
    {
        if (preg_match('/<\?|(?<!\w)@php\b/i', $template)) {
            static::refuse('php');
        }

        // Blade renders the view when the text is nothing but its name
        if (strlen($template) <= PHP_MAXPATHLEN && view()->exists($template)) {
            static::refuse($template);
        }

        $tokens = static::withoutRegistered(static::tokenize($template), $registered);

        foreach ($tokens as $index => $token) {
            $id = static::id($token);
            $text = static::text($token);
            $previous = static::id($tokens[$index - 1] ?? null);
            $next = static::id($tokens[$index + 1] ?? null);
            $isMember = in_array($previous, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);
            $isStatic = $previous === T_DOUBLE_COLON;

            // $ on its own starts a variable variable, |> calls what stands behind it
            if (in_array($token, ['`', '$'], true)
                || ($text === '|>' && ! in_array($id, [T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true))
                || (! $isMember && ! $isStatic && in_array($id, static::FORBIDDEN_TOKENS, true))
            ) {
                static::refuse($text);
            }

            if ($id === T_VARIABLE) {
                static::assertVariable($tokens, $index);
            }

            if ($id === '(' && in_array($previous, static::CALLABLE_ENDINGS, true)) {
                static::refuse(static::text($tokens[$index - 1]) . '()');
            }

            // A member whose name is not written out: ->$name, ->{...}, ::{...}, ::$name
            // After :: a keyword such as default keeps its own token, so the name is checked by its text
            if (($isMember || $isStatic) && ! preg_match('/^[a-z_]\w*$/i', $text)) {
                static::refuse(static::text($tokens[$index - 1]) . $text);
            }

            if ($next === '(') {
                $argument = static::id($tokens[$index + 2] ?? null);

                if ($isMember) {
                    static::assertMethod($text, $argument);
                } elseif ($isStatic) {
                    static::assertStaticCall(static::text($tokens[$index - 2] ?? ''), $text, $argument);
                } elseif (in_array($id, static::NAME_TOKENS, true)
                    && ! in_array(strtolower(ltrim($text, '\\')), static::$functions, true)
                ) {
                    static::refuse($text . '()');
                }
            } elseif ($isMember
                && in_array($next, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
                && static::id($tokens[$index + 3] ?? null) === '('
                && in_array(strtolower($text), [...static::CALLBACK_METHODS, ...static::RETRIEVER_METHODS], true)
            ) {
                // $orders->map->name() calls name on every item
                static::refuse('->' . $text . '->');
            }
        }
    }

    protected static function assertMethod(string $name, int|string|null $argument = null): void
    {
        $method = strtolower($name);

        if (preg_match(static::FORBIDDEN_METHODS, $method)
            || (
                in_array($method, static::CALLBACK_METHODS, true)
                && ! in_array($argument, [')', T_FN, T_FUNCTION], true)
            )
            || (in_array($method, static::RETRIEVER_METHODS, true) && in_array($argument, ['[', T_ARRAY], true))
        ) {
            static::refuse('->' . $name . '()');
        }
    }

    protected static function assertStaticCall(
        string $name,
        string $method,
        int|string|null $argument = null
    ): void {
        $class = class_exists($name) || enum_exists($name) ? new ReflectionClass($name)->getName() : null;

        if (in_array(strtolower($method), static::LIVEWIRE_METHODS[$class ?? ''] ?? [], true)) {
            return;
        }

        if (is_null($class)
            || ! (
                in_array($class, static::$classes, true)
                || is_subclass_of($class, Model::class)
                || is_subclass_of($class, UnitEnum::class)
                || is_subclass_of($class, FluxEnum::class)
                || str_starts_with($class, app()->getNamespace())
            )
        ) {
            static::refuse($name . '::');
        }

        static::assertMethod($method, $argument);

        $reflection = method_exists($class, $method) ? new ReflectionMethod($class, $method) : null;

        // Str::of() returns an object whose methods take the name of a function
        if (preg_match(static::FORBIDDEN_STATIC_METHODS, $reflection?->getName() ?? $method)
            || ($class === Str::class && in_array(strtolower($method), ['matchall', 'of'], true))
        ) {
            static::refuse($name . '::' . $method . '()');
        }

        foreach ($reflection?->getParameters() ?? [] as $parameter) {
            if ($parameter->getName() === 'callback'
                || preg_match('/\b(callable|Closure)\b/', (string) $parameter->getType())
            ) {
                static::refuse($name . '::' . $method . '()');
            }
        }
    }

    protected static function assertVariable(array $tokens, int $index): void
    {
        $name = $tokens[$index][1];

        // What the loop directives compile to. $__env only as the object their four calls go to.
        if ($name === '$__env') {
            $method = strtolower(static::text($tokens[$index + 2] ?? ''));

            if (static::id($tokens[$index + 1] ?? null) === T_OBJECT_OPERATOR
                && in_array($method, static::LOOP_METHODS, true)
                && static::id($tokens[$index + 3] ?? null) === '('
            ) {
                return;
            }
        }

        if ($name === '$__currentLoopData' || preg_match('/^\$__empty_\d+$/', $name)) {
            return;
        }

        if (str_starts_with($name, '$_') || in_array($name, ['$GLOBALS', '$this', '$app'], true)) {
            static::refuse($name);
        }
    }

    protected static function id(array|string|null $token): int|string|null
    {
        return is_array($token) ? $token[0] : $token;
    }

    protected static function refuse(string $what): never
    {
        throw new InvalidArgumentException(__('The template uses :what, which is not available in templates.', [
            'what' => $what,
        ]));
    }

    protected static function text(array|string $token): string
    {
        return is_array($token) ? $token[1] : $token;
    }

    protected static function tokenize(string $template): array
    {
        return array_values(array_filter(
            token_get_all(Blade::compileString($template)),
            fn (array|string $token): bool => ! is_array($token)
                || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
    }

    /**
     * Takes the registered statements out of the compiled template. Taking them out of its text would check
     * another template than the one that is rendered.
     */
    protected static function withoutRegistered(array $tokens, array $registered): array
    {
        $signature = fn (array|string $token): array => [static::id($token), trim(static::text($token))];
        $signatures = array_map($signature, $tokens);
        $statements = array_map(
            fn (string $statement): array => array_map($signature, static::tokenize($statement)),
            array_unique($registered)
        );

        $remaining = [];
        for ($index = 0, $count = count($tokens); $index < $count; $index++) {
            foreach ($statements as $statement) {
                if (array_slice($signatures, $index, count($statement)) === $statement) {
                    $index += count($statement) - 1;

                    continue 2;
                }
            }

            $remaining[] = $tokens[$index];
        }

        return $remaining;
    }
}
