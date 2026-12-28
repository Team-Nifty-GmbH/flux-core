<?php

namespace FluxErp\Http\Middleware;

use Closure;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeBalanceAdjustment;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\Permission;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeSurcharge;
use FluxErp\Traits\Model\HasModelPermission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use ReflectionMethod;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Guard;
use Spatie\Permission\Traits\HasRoles;
use Symfony\Component\HttpFoundation\Response;

class SearchModelPermission
{
    // without the personnel data permission an employee search serves selects only
    protected array $employeeSelectColumns = [
        'id',
        'name',
        'user_id',
        'tenant_id',
        'employee_department_id',
        'location_id',
        'supervisor_id',
        'is_active',
    ];

    protected array $employeeSelectParameters = [
        'search',
        'selected',
        'limit',
        'option-value',
        'where',
        'whereIn',
        'whereNotIn',
        'whereNull',
        'whereNotNull',
    ];

    protected array $personnelModels = [
        AbsenceRequest::class,
        Employee::class,
        EmployeeBalanceAdjustment::class,
        EmployeeChangeRequest::class,
        EmployeeDay::class,
        EmployeeWorkTimeModel::class,
        WorkTime::class,
        WorkTimeSurcharge::class,
    ];

    public static function personnelDataPermission(): string
    {
        return 'search.personnel-data';
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $model = $request->route('model');

        if (
            ! $user
            || ! is_string($model)
            || ! in_array(HasRoles::class, class_uses_recursive($user))
            || $user->hasRole('Super Admin')
        ) {
            return $next($request);
        }

        $model = morphed_model($model) ?? qualify_model(str_replace('/', '\\', $model));

        if (! $model || ! class_exists($model) || ! is_a($model, Model::class, true)) {
            return $next($request);
        }

        $instance = app($model);
        $this->authorize($user, $instance);

        if ($this->isPersonnelModel($instance) && ! $user->can(static::personnelDataPermission())) {
            abort_unless($this->isModel($instance, Employee::class), 403);

            $parameters = Arr::only($request->all(), $this->employeeSelectParameters);

            // the full text index holds every employee field, a select searches the name only
            if (array_key_exists('search', $parameters)) {
                $parameters['searchFields'] = ['name'];
            }

            $request->query->replace();
            $request->replace($parameters);
            $request->attributes->set('searchColumns', $this->employeeSelectColumns);
        }

        foreach ($this->relationPaths($request) as $path) {
            $related = $instance;

            foreach (explode('.', $path) as $segment) {
                $relation = $this->relation($related, $segment);

                if (! $relation) {
                    break;
                }

                abort_if($relation instanceof MorphTo, 403);

                $related = $relation->getRelated();
                $this->authorize($user, $related);

                abort_if(
                    $this->isPersonnelModel($related) && ! $user->can(static::personnelDataPermission()),
                    403
                );
            }
        }

        return $next($request);
    }

    protected function authorize(Authenticatable $user, Model $model): void
    {
        if (
            ! in_array(HasModelPermission::class, class_uses_recursive($model))
            || ! resolve_static($model::class, 'hasPermission')
        ) {
            return;
        }

        $permission = 'model.' . $model->getMorphClass() . '.get';
        $permissions = resolve_static(Permission::class, 'query')
            ->where('name', $permission)
            ->whereIn('guard_name', Guard::getNames($user))
            ->get(['id', 'name', 'guard_name']);

        if ($permissions->isNotEmpty() && ! $user->hasAnyPermission($permissions)) {
            throw UnauthorizedException::forPermissions([$permission]);
        }
    }

    // a customized class does not have to extend the core class, so the bound class counts as well
    protected function isModel(Model $model, string $class): bool
    {
        return is_a($model, $class) || is_a($model, resolve_static($class, 'class'));
    }

    protected function isPersonnelModel(Model $model): bool
    {
        foreach ($this->personnelModels as $class) {
            if ($this->isModel($model, $class)) {
                return true;
            }
        }

        return false;
    }

    protected function relation(Model $model, string $name): ?Relation
    {
        if (! $model->relationResolver($model::class, $name)) {
            if (! method_exists($model, $name)) {
                return null;
            }

            $type = new ReflectionMethod($model, $name)->getReturnType();

            if (! $type) {
                abort_unless(method_exists(Model::class, $name), 403);

                return null;
            }

            $classes = preg_split('/[|&()?]/', (string) $type, flags: PREG_SPLIT_NO_EMPTY);

            if (! array_filter($classes, fn (string $class): bool => is_a($class, Relation::class, true))) {
                return null;
            }
        }

        $relation = $model->{$name}();

        return $relation instanceof Relation ? $relation : null;
    }

    protected function relationPaths(Request $request): array
    {
        $relationArgument = fn (mixed $value): mixed => is_array($value)
            ? data_get($value, 'relation') ?? Arr::first($value)
            : $value;

        $paths = array_merge(
            array_map(
                fn (mixed $field): mixed => is_string($field) && str_contains($field, '.')
                    ? Str::beforeLast($field, '.')
                    : null,
                Arr::wrap($request->input('searchFields'))
            ),
            $this->withPaths(Arr::wrap($request->input('with'))),
            Arr::wrap($request->input('fields')),
            Arr::wrap($request->input('appends')),
            Arr::wrap($request->input('whereHas')),
            Arr::wrap($request->input('whereDoesntHave')),
            [
                $relationArgument($request->input('whereRelation')),
                $relationArgument($request->input('whereDoesntHaveRelation')),
                $relationArgument($request->input('doesntHave')),
            ],
        );

        return array_unique(array_filter($paths, fn (mixed $path): bool => is_string($path) && $path !== ''));
    }

    protected function withPaths(array $with, string $prefix = ''): array
    {
        $paths = [];

        foreach ($with as $key => $value) {
            $path = is_string($key) ? $key : $value;

            if (is_string($path)) {
                $path = $prefix . Str::before($path, ':');
                $paths[] = $path;
            }

            if (is_array($value)) {
                $paths = array_merge(
                    $paths,
                    $this->withPaths($value, is_string($key) ? $path . '.' : $prefix)
                );
            }
        }

        return $paths;
    }
}
