<?php

namespace FluxErp\Jobs;

use FluxErp\Contracts\MarksMailMessagesAnswered;
use FluxErp\Models\Communication;
use FluxErp\Traits\Action\ChecksMailServerSupport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class MarkMailMessageAnsweredJob implements ShouldQueue
{
    use ChecksMailServerSupport, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly Communication $communication) {}

    public function handle(): void
    {
        $mailAccount = $this->communication->mailAccount;

        if (! $mailAccount
            || ! $this->communication->mailFolder
            || blank($this->communication->message_uid)
            || $this->mailServerSupportError($mailAccount, MarksMailMessagesAnswered::class)
        ) {
            return;
        }

        $this->mailDriver($mailAccount)->markMessageAnswered($this->communication);
    }
}
