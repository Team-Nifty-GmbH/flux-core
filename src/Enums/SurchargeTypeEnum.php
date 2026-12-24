<?php

namespace FluxErp\Enums;

use FluxErp\Enums\Traits\EnumTrait;
use FluxErp\Support\Enums\FluxEnum;

class SurchargeTypeEnum extends FluxEnum
{
    use EnumTrait;

    final public const string Night = 'night';

    final public const string Sunday = 'sunday';

    final public const string Holiday = 'holiday';

    final public const string Date = 'date';
}
