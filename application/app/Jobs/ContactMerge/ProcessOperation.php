<?php

namespace App\Jobs\ContactMerge;

use App\Models\Integrations\ContactMerge\Operation;
use App\Services\ContactMerge\Operations;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class ProcessOperation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $timeout = 180;

    public function __construct(public int $operationId)
    {
        $this->onConnection('redis')->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->operationId;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('contact-merge:'.$this->operationId))->dontRelease()->expireAfter(240)];
    }

    public function handle(Operations $operations): void
    {
        if ($op = Operation::find($this->operationId)) {
            $operations->process($op);
        }
    }
}
