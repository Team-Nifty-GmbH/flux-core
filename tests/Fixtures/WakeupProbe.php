<?php

namespace FluxErp\Tests\Fixtures;

class WakeupProbe
{
    public static bool $wokeUp = false;

    public function __wakeup(): void
    {
        static::$wokeUp = true;
    }
}
