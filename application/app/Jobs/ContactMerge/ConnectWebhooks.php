<?php

namespace App\Jobs\ContactMerge;

use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Webhooks;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ConnectWebhooks implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 1800;

    public $tries = 4;

    public $backoff = [30, 120, 300];

    public function __construct(public int $settingId, public int $accountId)
    {
        $this->onConnection('redis')->onQueue('default');
    }

    public static function dispatchAfterCommit(int $settingId, int $accountId): void
    {
        // PendingDispatch acquires the unique cache lock before the queue's afterCommit handling.
        DB::afterCommit(static function () use ($settingId, $accountId): void {
            self::dispatch($settingId, $accountId);
        });
    }

    public function uniqueId(): string
    {
        return $this->settingId.'.'.$this->accountId;
    }

    public function handle(Webhooks $webhooks): void
    {
        $setting = Setting::where('account_id', $this->accountId)->find($this->settingId);
        if ($setting) {
            $webhooks->connect($setting);
        }
    }
}
