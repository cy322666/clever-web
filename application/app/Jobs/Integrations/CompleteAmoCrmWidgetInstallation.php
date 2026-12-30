<?php

namespace App\Jobs\Integrations;

use App\Exceptions\WorkflowAmoCrmAccountAlreadyLinked;
use App\Jobs\Concerns\BuildsHorizonTags;
use App\Services\Integrations\AmoCrmWidgetInstallationService;
use App\Services\Integrations\AmoCrmWidgetLifecycleTelegramNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

class CompleteAmoCrmWidgetInstallation implements ShouldQueue
{
    use BuildsHorizonTags, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(
        public string $encryptedAuthorizationCode,
        public string $referer,
        public string $widget = 'workflows',
        public ?string $completionToken = null,
        public ?int $platformUserId = null,
    ) {
        $this->onQueue('default');
    }

    public function tags(): array
    {
        return $this->horizonTags([
            'platform:installation',
            'integration:amoCRM',
            'widget:'.$this->widget,
            'queue:default',
        ]);
    }

    public function handle(AmoCrmWidgetInstallationService $installation): void
    {
        $arguments = [
            Crypt::decryptString($this->encryptedAuthorizationCode),
            $this->referer,
            $this->widget,
        ];
        if ($this->platformUserId ?? null) {
            $arguments[] = $this->platformUserId;
        }
        try {
            $result = $installation->install(...$arguments);
        } catch (WorkflowAmoCrmAccountAlreadyLinked) {
            if ($this->completionToken ?? null) {
                app(\App\Services\Integrations\AmoCrmInstallationStatus::class)->put($this->completionToken, [
                    'status' => 'account_conflict', 'widget' => 'workflows',
                ]);
                app(\App\Services\Workflows\WorkflowInstallationStatus::class)->put($this->completionToken, [
                    'status' => 'account_conflict',
                ]);
            }

            return;
        }

        if ($this->completionToken ?? null) {
            app(\App\Services\Integrations\AmoCrmInstallationStatus::class)->put($this->completionToken, [
                'status' => 'completed',
                'widget' => $this->widget,
                'user_id' => (int) $result['user']->id,
                'created_user' => $result['created_user'] ?? null,
                'welcome_version' => $result['welcome_version'] ?? null,
                'welcome_sent' => $result['welcome_sent'] ?? false,
            ]);
        }

        if ($this->widget === 'workflows' && ($this->completionToken ?? null)) {
            app(\App\Services\Workflows\WorkflowInstallationStatus::class)->put($this->completionToken, [
                'status' => 'completed',
                'user_id' => (int) $result['user']->id,
            ]);
        }

        if ($this->widget === 'finder' && ($this->completionToken ?? null)) {
            app(\App\Services\Finder\InstallationStatus::class)->put($this->completionToken, [
                'status' => 'completed',
                'user_id' => (int) $result['user']->id,
                'domain' => $result['account']->subdomain.'.amocrm.'.($result['account']->zone ?: 'ru'),
            ]);
        }

        app(AmoCrmWidgetLifecycleTelegramNotifier::class)->notify('install', $this->widget, [], [
            'user_email' => $result['user']->email,
            'account_id' => $result['account']->amo_account_id,
            'referer' => $result['account']->subdomain.'.amocrm.'.($result['account']->zone ?: 'ru'),
            'client_id' => $result['account']->client_id,
        ]);
    }

    public function failed(Throwable $exception): void
    {
        if ($this->completionToken ?? null) {
            app(\App\Services\Integrations\AmoCrmInstallationStatus::class)->put($this->completionToken, [
                'status' => 'failed', 'widget' => $this->widget,
            ]);
        }

        if ($this->widget === 'workflows' && ($this->completionToken ?? null)) {
            app(\App\Services\Workflows\WorkflowInstallationStatus::class)->put($this->completionToken, ['status' => 'failed']);
        }

        if ($this->widget === 'finder' && ($this->completionToken ?? null)) {
            app(\App\Services\Finder\InstallationStatus::class)->put($this->completionToken, ['status' => 'failed']);
        }

        Log::critical('amocrm.widget.install failed', [
            'widget' => $this->widget,
            'referer' => $this->referer,
            'error' => $exception->getMessage(),
        ]);

        $prefix = 'services.amocrm.widgets.'.$this->widget.'.';
        $fallbackToPlatform = $this->widget !== 'import-excel' && $this->widget !== 'yclients'
            && (bool) config($prefix.'fallback_to_platform_credentials', true);

        app(AmoCrmWidgetLifecycleTelegramNotifier::class)->notify('install_failed', $this->widget, [], [
            'user_id' => $this->platformUserId ?? null,
            'referer' => $this->referer,
            'client_id' => config($prefix.'client_id')
                ?: ($fallbackToPlatform ? config('services.amocrm.client_id') : null),
            'exception' => $exception,
        ]);
    }
}
