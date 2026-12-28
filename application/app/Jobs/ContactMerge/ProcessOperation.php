<?php

namespace App\Jobs\ContactMerge;

use App\Models\Integrations\ContactMerge\Operation;
use App\Services\ContactMerge\Operations;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ProcessOperation implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $timeout = 180;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public function __construct(public int $operationId)
    {
        $this->onConnection('redis')->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->operationId;
    }

    public static function dispatchAfterCommit(int $id, ?Carbon $dueAt = null): void
    {
        // Register after commit so a rolled-back operation cannot hold the unique queue lock.
        DB::afterCommit(static function () use ($id, $dueAt): void {
            self::dispatch($id)->delay($dueAt?->isFuture() ? $dueAt : null);
        });
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('contact-merge:'.$this->operationId))->releaseAfter(1)->expireAfter(240)];
    }

    public function handle(Operations $operations): void
    {
        if ($op = Operation::find($this->operationId)) {
            $operations->process($op);
            if ($op->due_at !== null) {
                self::dispatchAfterCommit($op->id, $op->due_at);
            }
        }
    }
}
