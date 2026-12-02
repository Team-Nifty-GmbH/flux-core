<?php

namespace FluxErp\Contracts;

use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;

interface ManagesMailFolders
{
    /**
     * Create the folder on the remote service, below the parent when one is given.
     * Throws when the remote service refuses the folder.
     *
     * @return array{slug: string, remote_id?: string|null} The attributes of the new mail folder.
     */
    public function createFolder(MailAccount $account, string $name, ?MailFolder $parent = null): array;

    /**
     * Rename the folder on the remote service.
     * Throws when the remote service refuses the new name.
     *
     * @return array<int, string> The new slug of every mail folder whose slug changed, keyed by its primary key.
     */
    public function renameFolder(MailFolder $folder, string $name): array;

    /**
     * Delete the folder on the remote service.
     * Throws when the folder still holds mails or subfolders there, or the remote service refuses it.
     */
    public function deleteFolder(MailFolder $folder): void;
}
