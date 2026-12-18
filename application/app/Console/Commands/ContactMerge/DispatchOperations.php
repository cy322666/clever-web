<?php

namespace App\Console\Commands\ContactMerge;

use App\Jobs\ContactMerge\ProcessOperation;
use App\Models\Integrations\ContactMerge\Operation;
use App\Services\ContactMerge\ChangePolling;
use App\Services\ContactMerge\Discovery;
use Illuminate\Console\Command;

class DispatchOperations extends Command
{
    protected $signature = 'contact-merge:dispatch';

    protected $description = 'Передать очереди запланированные операции с дублями контактов';

    public function handle(Discovery $discovery, ChangePolling $polling): int
    {
        Operation::where('due_at', '<=', now())->orderBy('due_at')->orderBy('id')->limit(500)->pluck('id')
            ->each(fn ($id) => ProcessOperation::dispatch($id));
        $discovery->recoverLostJobs();
        $polling->schedule();

        return self::SUCCESS;
    }
}
