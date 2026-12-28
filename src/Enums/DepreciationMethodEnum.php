<?php

namespace FluxErp\Enums;

use FluxErp\Enums\Traits\EnumTrait;
use FluxErp\Support\Enums\FluxEnum;

class DepreciationMethodEnum extends FluxEnum
{
    use EnumTrait;

    final public const string Linear = 'linear';
}
