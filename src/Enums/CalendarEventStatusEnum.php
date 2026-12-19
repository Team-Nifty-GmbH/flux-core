<?php

namespace FluxErp\Enums;

use FluxErp\Enums\Traits\EnumTrait;

enum CalendarEventStatusEnum: string
{
    use EnumTrait;

    case Busy = 'busy';

    case Tentative = 'tentative';

    case Free = 'free';

    case OutOfOffice = 'out_of_office';
}
