<?php

namespace App\Console\Commands\ContactMerge;

use App\Services\ContactMerge\Webhooks;
use Illuminate\Console\Command;

final class CheckWebhooks extends Command
{
    protected $signature = 'contact-merge:check-webhooks';

    protected $description = 'Проверить подписки активной автообработки контактов в фоне';

    public function handle(Webhooks $webhooks): int
    {
        $webhooks->scheduleChecks();

        return self::SUCCESS;
    }
}
