<?php

namespace FluxErp\Enums;

use FluxErp\Enums\Traits\EnumTrait;

enum PayrollRunStateEnum: string
{
    use EnumTrait;

    case Open = 'open';

    case Closed = 'closed';
}
