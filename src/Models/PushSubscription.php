<?php

namespace FluxErp\Models;

use FluxErp\Contracts\ExcludedFromSearch;
use FluxErp\Traits\Model\BroadcastsEvents;
use FluxErp\Traits\Model\ResolvesRelationsThroughContainer;

class PushSubscription extends \NotificationChannels\WebPush\PushSubscription implements ExcludedFromSearch
{
    use BroadcastsEvents, ResolvesRelationsThroughContainer;
}
