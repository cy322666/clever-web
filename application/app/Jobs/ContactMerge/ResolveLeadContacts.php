<?php

namespace App\Jobs\ContactMerge;

use App\Services\ContactMerge\Discovery;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class ResolveLeadContacts implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [15, 60, 180];

    public int $uniqueFor = 900;

    public function __construct(
        public int $settingId,
        public string $scope,
        public int $leadId,
        public string $fingerprint,
    ) {
        $this->onConnection('redis')->onQueue('default');
    }

    public function uniqueId(): string
    {
        return 'cm-lead:'.$this->scope.':'.$this->fingerprint;
    }

    public function handle(Discovery $discovery): void
    {
        if (! Cache::has($this->uniqueId())) {
            $discovery->resolveLead($this->settingId, $this->scope, $this->leadId, $this->fingerprint);
            Cache::put($this->uniqueId(), true, now()->addDay());
        }
    }
}
