<?php

namespace FluxErp\Enums;

enum FixedAssetDepreciationStatusEnum: string
{
    case Booked = 'Booked';

    case DepreciatedElsewhere = 'Depreciated Elsewhere';

    case Disposed = 'Disposed';

    case Due = 'Due';

    case Open = 'Open';
}
