<?php

namespace FluxErp\Contracts;

use FluxErp\Models\Communication;

interface MarksMailMessagesAnswered
{
    /**
     * Mark the mail as answered on the remote service.
     * Throws when the remote service refuses the change.
     */
    public function markMessageAnswered(Communication $message): void;
}
