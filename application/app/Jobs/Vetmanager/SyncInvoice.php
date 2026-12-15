<?php

namespace App\Jobs\Vetmanager;

use App\Jobs\Concerns\BuildsHorizonTags;
use App\Models\Integrations\Vetmanager\Setting;
use App\Services\Vetmanager\InvoiceSynchronizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

class SyncInvoice implements ShouldQueueAfterCommit
{
    use BuildsHorizonTags, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public int $timeout = 120;

    public array $backoff = [15, 60, 180];

    public function __construct(
        public int $settingId,
        public int $accountId,
        public string $invoiceId,
        public string $event,
        public ?string $clientId,
        public ?string $invoiceDate,
    ) {
        $this->onQueue('vetmanager_visit');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('vetmanager-invoice:'.$this->settingId.':'.$this->invoiceId))
                ->releaseAfter(15)
                ->expireAfter(150),
        ];
    }

    public function tags(): array
    {
        return $this->horizonTags([
            'widget:vetmanager',
            'queue:vetmanager_visit',
            'vetmanager_invoice:'.$this->invoiceId,
        ]);
    }

    public function handle(InvoiceSynchronizer $synchronizer): void
    {
        $setting = Setting::query()->with('account')->find($this->settingId);

        if (! $setting?->active || (int) $setting->account_id !== $this->accountId || ! $setting->account?->active
            || $setting->activeSyncSource() !== Setting::SOURCE_INVOICES) {
            return;
        }

        $synchronizer->synchronize($setting, $this->invoiceId, $this->event, $this->clientId, $this->invoiceDate);
    }
}
