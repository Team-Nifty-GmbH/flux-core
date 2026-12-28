<?php

namespace FluxErp\Enums;

use FluxErp\Enums\Traits\EnumTrait;
use FluxErp\Support\Enums\FluxEnum;

class CalendarEventStatusEnum extends FluxEnum
{
    use EnumTrait;

    final public const string Busy = 'busy';

    final public const string Tentative = 'tentative';

    final public const string Free = 'free';

    final public const string OutOfOffice = 'out_of_office';
}
