<?php

namespace FluxErp\Actions;

use Closure;
use FluxErp\Contracts\SupportsBulkExecution;
use FluxErp\Models\Permission;
use FluxErp\Models\Token;
use FluxErp\Rulesets\FluxRuleset;
use FluxErp\Traits\Action\HasActionEvents;
use FluxErp\Traits\Action\SupportsApiRequests;
use FluxErp\Traits\Action\SupportsTesting;
use FluxErp\Traits\Makeable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Conditionable;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Throwable;

abstract class FluxAction
{
    use Conditionable, HasActionEvents, Makeable, SupportsApiRequests, SupportsTesting;

    protected static bool $hasPermission = true;

    private static bool $enforcesPermissions = false;

    protected ?Authenticatable $actingAs;

    protected array $data;

    protected array $dontTrim = [];

    protected bool $keepEmptyStrings = false;

    protected mixed $result = null;

    protected array $rules = [];

    abstract public static function models(): array;

    abstract public function performAction(): mixed;

    public function __construct(Arrayable|array $data = [], bool $keepEmptyStrings = false)
    {
        $this->fireActionEvent(event: 'booting', halt: false);

        static::bootTraits();
        $this->keepEmptyStrings = $keepEmptyStrings;
        $data = $data instanceof Arrayable ? $data->toArray() : $data;
        $this->boot($data);

        $this->fireActionEvent(event: 'booted', halt: false);
    }

    public function __serialize(): array
    {
        $data = array_diff_key(get_object_vars($this), array_flip($this->nonSerializableProperties()));

        try {
            serialize($data['rules'] ?? null);
        } catch (Throwable) {
            unset($data['rules']);
        }

        return $data;
    }

    public function __unserialize(array $data): void
    {
        foreach ($data as $key => $value) {
            $this->{$key} = $value;
        }

        if (! array_key_exists('rules', $data)) {
            $this->setRulesFromRulesets();
        }
    }

    /**
     * Permission checks always pass on the console. Within the callback they run against the authenticated user,
     * just like in a request. An action that never calls checkPermission() or canPerformAction() stays unchecked,
     * one that overrides canPerformAction() has to ask enforcesPermissions() itself.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function enforcePermissions(Closure $callback): mixed
    {
        $previous = self::$enforcesPermissions;
        self::$enforcesPermissions = true;

        try {
            return $callback();
        } finally {
            self::$enforcesPermissions = $previous;
        }
    }

    public static function enforcesPermissions(): bool
    {
        return self::$enforcesPermissions;
    }

    public static function canPerformAction(bool $throwException = true): bool
    {
        if (
            ! static::hasPermission()
            || (! self::$enforcesPermissions && app()->runningInConsole() && ! app()->runningUnitTests())
        ) {
            return true;
        }

        $permission = 'action.' . static::name();

        $user = auth()->user();

        if (! $user && self::$enforcesPermissions) {
            if ($throwException) {
                throw UnauthorizedException::notLoggedIn();
            }

            return false;
        }

        if ($user?->can($permission)) {
            return true;
        }

        // A token holds only what it was granted, a permission missing from the store grants nothing
        if (! $user instanceof Token) {
            try {
                resolve_static(Permission::class, 'findByName', ['name' => $permission]);
            } catch (PermissionDoesNotExist) {
                return true;
            }
        }

        if ($throwException) {
            throw UnauthorizedException::forPermissions([$permission]);
        }

        return false;
    }

    public static function description(): ?string
    {
        return Str::of(class_basename(static::class))
            ->headline()
            ->lower()
            ->toString();
    }

    public static function hasPermission(): bool
    {
        return static::$hasPermission;
    }

    public static function name(): string
    {
        $exploded = explode('_', Str::snake(class_basename(static::class)));
        $function = array_shift($exploded);

        return implode('_', $exploded) . '.' . $function;
    }

    protected static function bootTraits(): void
    {
        $class = static::class;
        $booted = [];

        foreach (class_uses_recursive($class) as $trait) {
            $method = 'boot' . class_basename($trait);

            if (method_exists($class, $method) && ! in_array($method, $booted)) {
                forward_static_call([$class, $method]);

                $booted[] = $method;
            }
        }
    }

    /**
     * @return class-string<FluxRuleset>|array<int, class-string<FluxRuleset>>
     */
    protected function getRulesets(): string|array
    {
        return [];
    }

    protected function boot(array $data): void
    {
        $this->setData($data, $this->keepEmptyStrings ?? false);
    }

    public function actingAs(?Authenticatable $user = null): static
    {
        $this->actingAs = $user;

        return $this;
    }

    public function addRules(array $rules): static
    {
        foreach ($rules as $key => $value) {
            data_set($this->rules, $key, array_merge(
                Arr::wrap(data_get($this->rules, $key, [])),
                Arr::wrap($value)
            ));
        }

        return $this;
    }

    public function checkPermission(): static
    {
        static::canPerformAction();

        return $this;
    }

    final public function execute(): mixed
    {
        if ($this->fireActionEvent(event: 'executing') === false) {
            return false;
        }

        $current = null;
        if (
            isset($this->actingAs)
            && (
                (is_null($this->getActingAs()) && ! is_null(auth()->user()))
                || (is_null(auth()->user()) && ! is_null($this->getActingAs()))
                || $this->getActingAs()?->isNot(auth()->user())
            )
        ) {
            $current = auth()->user();
            if ($this->getActingAs()) {
                auth()->setUser($this->getActingAs());
            } elseif (method_exists(auth(), 'logout')) {
                auth()->logout();
            }
        }

        $isBulk = $this instanceof SupportsBulkExecution
            && count($this->data) > 0
            && array_is_list($this->data);

        // Only wrap in a transaction if not already inside one. Nested actions
        // (e.g. CreateOrder calling CreateOrderPosition) would otherwise create
        // deeply nested savepoints whose retry logic can desynchronize Laravel's
        // transaction counter — breaking RefreshDatabase rollback in tests and
        // risking inconsistent state on deadlock retry in production.
        if (DB::transactionLevel() === 0) {
            // performAction() may consume $this->data, so every attempt starts
            // from the data of the first one.
            $data = $this->data;
            DB::transaction(function () use ($data, $isBulk): void {
                $this->data = $data;
                $this->bulkPerformAction($isBulk);
            }, 5);
        } else {
            $this->bulkPerformAction($isBulk);
        }

        if ($current) {
            if (method_exists(auth(), 'login')) {
                auth()->login($current);
            } else {
                auth()->setUser($current);
            }
        } elseif (isset($this->actingAs)) {
            if (method_exists(auth(), 'logout')) {
                auth()->logout();
            } else {
                auth()->forgetUser();
            }
        }

        $this->fireActionEvent(event: 'executed', halt: false);

        return $this->result;
    }

    public function getActingAs(): ?Authenticatable
    {
        return $this->actingAs;
    }

    public function getData(?string $key = null, mixed $default = null): mixed
    {
        return $key ? data_get($this->data, $key, $default) : $this->data;
    }

    public function getResult(): mixed
    {
        return $this->result;
    }

    public function getRules(): array
    {
        return $this->rules;
    }

    public function mergeRules(array $rules): static
    {
        $this->rules = array_merge($this->rules, $rules);

        return $this;
    }

    public function setData(array|Arrayable $data, bool $keepEmptyStrings = false): static
    {
        if (! is_array($data)) {
            $data = $data->toArray();
        }

        $data = $this->trimStrings($data);
        $this->data = $keepEmptyStrings ? $data : $this->convertEmptyStringToNull($data);

        return $this;
    }

    public function setResult(mixed $result): static
    {
        $this->result = $result;

        return $this;
    }

    public function setRules(array $rules): static
    {
        $this->rules = $rules;

        return $this;
    }

    public function setRulesFromRulesets(): static
    {
        foreach (Arr::wrap($this->getRulesets()) as $ruleset) {
            $this->mergeRules(resolve_static($ruleset, 'getRules'));
        }

        return $this;
    }

    final public function validate(): static
    {
        if (! $this->rules) {
            $this->setRulesFromRulesets();
        }

        if ($this instanceof SupportsBulkExecution
            && count($this->data) > 0
            && array_is_list($this->data)
        ) {
            $bulk = $this->data;
            $data = [];

            foreach ($bulk as $item) {
                $this->data = $item;

                $this->fireActionEvent(event: 'preparingForValidation');
                $this->prepareForValidation();

                if ($this->fireActionEvent(event: 'validating') !== false) {
                    $this->validateData();

                    $this->fireActionEvent(event: 'validated', halt: false);
                }

                $data[] = $this->data;
            }

            $this->data = $data;
        } else {
            $this->fireActionEvent(event: 'preparingForValidation');
            $this->prepareForValidation();

            if ($this->fireActionEvent(event: 'validating') !== false) {
                $this->validateData();

                $this->fireActionEvent(event: 'validated', halt: false);
            }
        }

        return $this;
    }

    protected function nonSerializableProperties(): array
    {
        return [
            'dispatcher',
        ];
    }

    protected function convertEmptyStringToNull(array $data): array
    {
        return array_map(function ($value) {
            if (is_array($value)) {
                return $this->convertEmptyStringToNull($value); // Recurse into sub-arrays
            }

            return $value === '' ? null : $value;
        }, $data);
    }

    protected function prepareForValidation(): void
    {
        //
    }

    protected function trimStrings(array $data): array
    {
        return Arr::map($data, function (mixed $value, int|string $key): mixed {
            if (in_array($key, $this->dontTrim, true)) {
                return $value;
            }

            if (is_array($value)) {
                return $this->trimStrings($value);
            }

            return is_string($value) ? Str::trim($value) : $value;
        });
    }

    protected function validateData(): void
    {
        $this->data = Validator::validate($this->getData(), $this->getRules());
    }

    final protected function bulkPerformAction(bool $isBulk): void
    {
        if ($isBulk) {
            $bulk = $this->data;
            $this->result = [];

            foreach ($bulk as $data) {
                $this->data = $data;
                $this->result[] = $this->performAction();
            }

            $this->data = $bulk;
        } else {
            $this->result = $this->performAction();
        }
    }
}
