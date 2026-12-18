<?php

namespace App\Jobs\ContactMerge;

use App\Services\ContactMerge\ChangePolling;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class PollChanges implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $timeout = 180;

    public int $tries = 1;

    public function __construct(public int $settingId, public int $accountId)
    {
        $this->onConnection('redis')->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->settingId.'.'.$this->accountId;
    }

    public function handle(ChangePolling $polling): void
    {
        $polling->run($this->settingId, $this->accountId);
    }
}
