<?php

namespace FluxErp\Support\Payroll;

use FluxErp\Contracts\PayrollTarget;
use InvalidArgumentException;

class PayrollTargetManager
{
    /**
     * @var array<string, class-string<PayrollTarget>>
     */
    protected array $targets = [];

    /**
     * @return array<string, class-string<PayrollTarget>>
     */
    public function all(): array
    {
        return $this->targets;
    }

    public function get(string $name): ?PayrollTarget
    {
        $class = data_get($this->targets, $name);

        return $class ? app($class) : null;
    }

    /**
     * @param  class-string<PayrollTarget>  $class
     */
    public function register(string $name, string $class): void
    {
        if (! is_a($class, PayrollTarget::class, true)) {
            throw new InvalidArgumentException(
                "The provided class '{$class}' does not implement " . PayrollTarget::class . '.'
            );
        }

        $this->targets[$name] = $class;
    }

    public function unregister(string $name): void
    {
        unset($this->targets[$name]);
    }
}
