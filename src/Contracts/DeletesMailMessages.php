<?php

namespace FluxErp\Contracts;

use FluxErp\Models\Communication;

interface DeletesMailMessages
{
    /**
     * Delete the mail permanently on the remote service, without moving it into a trash folder.
     * Throws when the remote service refuses the deletion.
     */
    public function deleteMessage(Communication $message): void;
}
