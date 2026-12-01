<?php

namespace FluxErp\Events\Order;

use FluxErp\Events\DocumentSignedEvent as BaseDocumentSignedEvent;

/**
 * @deprecated Use FluxErp\Events\DocumentSignedEvent, this class is removed with the next major release.
 *             Signatures dispatch the new class, so listeners registered for this class no longer fire.
 */
class DocumentSignedEvent extends BaseDocumentSignedEvent {}
