<?php

namespace App\Console\Commands\Payments;

use App\Jobs\Payments\ProcessSync;
use App\Models\Integrations\Adesk\Setting;
use App\Models\Payments\Sync;
use Illuminate\Console\Command;

class DispatchAdesk extends Command
{
    protected $signature = 'adesk:dispatch';

    protected $description = 'Платежи Adesk. Повторы, сверка и просрочки';

    public function handle(): int
    {
        $connections = Setting::where('enabled', true)->where('active', true)
            ->whereHas('user', fn ($user) => $user->where('active', true)
                ->when(\App\Models\App::inDevelopment('adesk'), fn ($q) => $q->where('is_root', true)));
        Sync::whereIn('connection_id', (clone $connections)->select('id'))
            ->whereIn('status', ['pending', 'running'])->where('available_at', '<=', now())
            ->chunkById(100, fn ($rows) => $rows->each(fn ($row) => ProcessSync::dispatch($row->id)));

        $connections->eachById(function (Setting $setting) {
            $setting->deals()->whereHas('plans', fn ($q) => $q->where('cancelled', false)->where('overdue', false)
                ->where('due_date', '<', today()->toDateString())->whereNull('pending')
                ->whereRaw('payment_plans.amount > (select coalesce(sum(amount), 0) from payment_operations
                    where plan_id = payment_plans.id and not planned and not removed)'))
                ->eachById(fn ($deal) => Sync::enqueue($setting->id, 'overdue', [], $deal,
                    "overdue:{$deal->id}:{$deal->revision}:".today()->toDateString()));
            if (now()->minute % 30 === 0) {
                foreach ($setting->deals()->distinct()->pluck('contractor_id') as $contractor) {
                    Sync::enqueue($setting->id, 'scan', compact('contractor'), key: "scan:$contractor:".now()->format('YmdHi'));
                }
            }
        });

        return self::SUCCESS;
    }
}
