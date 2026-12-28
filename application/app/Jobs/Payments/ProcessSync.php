<?php

namespace App\Jobs\Payments;

use App\Models\Integrations\Adesk\Setting;
use App\Models\Payments\Sync;
use App\Services\Payments\Adesk\AdeskException;
use App\Services\Payments\Adesk\Crm;
use App\Services\Payments\Adesk\Import;
use App\Services\Payments\Adesk\Publish;
use App\Services\Payments\Ledger;
use App\Services\Payments\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ProcessSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $syncId)
    {
        $this->onQueue('default');
    }

    public function handle(Import $import, Publish $publish, Crm $crm, Ledger $ledger): void
    {
        $sync = Sync::find($this->syncId);
        if (! $sync) {
            return;
        }
        // One writer per connection, including the manual matching endpoint.
        $lock = Cache::lock("payments:{$sync->connection_id}", 150);
        if (! $lock->get()) {
            // The scheduler also recovers rows when a worker exits or a synchronous
            // queue attempts to execute a nested job before the lock is released.
            if (config('queue.default') !== 'sync') {
                self::dispatch($sync->id)->delay(now()->addSeconds(4));
            }

            return;
        }
        try {
            $sync->refresh();
            if (! in_array($sync->status, ['pending', 'running'], true) || $sync->available_at?->isFuture()) {
                return;
            }
            $setting = Setting::find($sync->connection_id);
            if (! $setting?->available()) {
                $sync->update(['available_at' => now()->addMinutes(15), 'detail' => 'Подключение приостановлено.']);

                return;
            }
            if ($sync->kind === 'crm' && $setting->syncs()->where('deal_id', $sync->deal_id)->where('kind', 'crm')
                ->where('id', '<', $sync->id)->whereIn('status', ['pending', 'running'])->exists()) {
                $sync->update(['available_at' => now()->addSeconds(10)]);
                if (config('queue.default') !== 'sync') {
                    self::dispatch($sync->id)->delay($sync->available_at);
                }

                return;
            }
            $sync->update(['status' => 'running', 'attempts' => $sync->attempts + 1, 'available_at' => now()->addMinutes(3)]);
            try {
                match ($sync->kind) {
                    'create', 'edit', 'cancel', 'adjust' => $this->publish($setting, $sync, $crm, $publish),
                    'webhook' => $import->webhook($setting, $sync->payload),
                    'scan' => $import->scan($setting, $sync->payload['contractor']),
                    'overdue' => $ledger->recalculate($setting->deals()->findOrFail($sync->deal_id)),
                    'crm' => $crm->deliver($setting, $sync),
                };
                $sync->update(['status' => 'done', 'detail' => null, 'available_at' => null]);
            } catch (Throwable $e) {
                $retry = $sync->attempts < 5 && (! $e instanceof AdeskException || $e->retryable);
                $sync->update([
                    'status' => $retry ? 'pending' : 'failed',
                    'available_at' => $retry ? now()->addSeconds([1 => 15, 2 => 60, 3 => 300, 4 => 900][$sync->attempts]) : null,
                    'detail' => $e instanceof AdeskException ? $e->getMessage() : 'Ошибка синхронизации ('.class_basename($e).', '.$e->getCode().').',
                ]);
            }
        } finally {
            $lock->release();
        }
    }

    private function publish(Setting $setting, Sync $sync, Crm $crm, Publish $publish): void
    {
        $deal = $setting->deals()->findOrFail($sync->deal_id);
        $lead = $crm->lead($setting, $deal->lead_id);
        $budget = Money::minor($lead['price'] ?? 0);
        if ($deal->budget !== $budget) {
            $deal->update(['budget' => $budget]);
        }
        $publish->run($setting, $sync);
    }
}
