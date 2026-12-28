<?php

namespace FluxErp\Jobs;

use FluxErp\Models\Communication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class AssignOrderToCommunicationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public array $backoff = [300, 900, 3600];

    public bool $deleteWhenMissingModels = true;

    public int $tries = 5;

    public function __construct(public readonly Communication $communication) {}

    public function handle(): void
    {
        $this->communication->assignOrderBySubject();
    }
}
