<?php

namespace App\Jobs\ContactMerge;

use App\Services\ContactMerge\Discovery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class RefreshContact implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 0;

    public int $maxExceptions = 4;

    public int $timeout = 240;

    public array $backoff = [10, 45, 120];

    public function __construct(public int $eventId)
    {
        $this->onConnection('redis')->onQueue('default');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('cm-event:'.$this->eventId))->expireAfter(280)->releaseAfter(10)];
    }

    public function failed(?Throwable $exception): void
    {
        app(Discovery::class)->failEvent($this->eventId);
    }

    public function handle(Discovery $discovery): void
    {
        if (! $discovery->refresh($this->eventId)) {
            $this->release(15);
        }
    }
}
