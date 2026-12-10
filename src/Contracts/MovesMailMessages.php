<?php

namespace FluxErp\Contracts;

use FluxErp\Models\Communication;
use FluxErp\Models\MailFolder;

interface MovesMailMessages
{
    /**
     * Move the mail into the target folder on the remote service.
     * Throws when the remote service refuses the move.
     *
     * @return string|null The id of the mail in the target folder, null when the service does not report it.
     */
    public function moveMessage(Communication $message, MailFolder $target): ?string;
}
