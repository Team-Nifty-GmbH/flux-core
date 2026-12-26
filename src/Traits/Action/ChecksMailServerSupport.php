<?php

namespace FluxErp\Traits\Action;

use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\MailAccount;

trait ChecksMailServerSupport
{
    protected function mailDriver(MailAccount $account): object
    {
        return app(MailDriverManager::class)->driver($account->protocol ?: 'imap');
    }

    /**
     * @param  class-string  $contract
     */
    protected function mailServerSupportError(MailAccount $account, string $contract): ?string
    {
        if (! $this->mailDriver($account) instanceof $contract
            || in_array($account->protocol, ['pop3', 'nntp'], true)
        ) {
            return __('This mail account cannot do this on its mail server.');
        }

        return $account->isSyncPaused() ? __('The mail account is paused after failed logins.') : null;
    }
}
