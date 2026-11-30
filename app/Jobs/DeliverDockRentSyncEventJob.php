<?php

namespace App\Jobs;

use App\Services\CentralAuth\DockRentSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DeliverDockRentSyncEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly int $outboxEventId,
    ) {}

    public function handle(DockRentSyncService $syncService): void
    {
        $result = $syncService->deliverAsync($this->outboxEventId);

        if (! $result['ok'] && ($result['should_retry'] ?? false) && ($result['delay_seconds'] ?? 0) > 0) {
            $this->release((int) $result['delay_seconds']);
        }
    }
}
