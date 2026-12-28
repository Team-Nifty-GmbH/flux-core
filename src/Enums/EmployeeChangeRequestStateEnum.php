<?php

namespace FluxErp\Enums;

use FluxErp\Enums\Traits\EnumTrait;

enum EmployeeChangeRequestStateEnum: string
{
    use EnumTrait;

    case Pending = 'pending';

    case Approved = 'approved';

    case Rejected = 'rejected';
}
