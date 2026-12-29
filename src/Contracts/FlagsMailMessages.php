<?php

namespace FluxErp\Contracts;

use FluxErp\Models\Communication;

interface FlagsMailMessages
{
    /**
     * Set or remove the read and flagged state of the mail on the remote service.
     * Throws when the remote service refuses the change.
     *
     * @param  array{is_seen?: bool, is_flagged?: bool}  $flags  Only the given keys are changed.
     */
    public function setMessageFlags(Communication $message, array $flags): void;
}
