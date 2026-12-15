<?php

namespace Tests\Feature\Vetmanager;

use App\Filament\Resources\Integrations\Vetmanager\Pages\EditVetmanager;
use App\Http\Controllers\Api\VetmanagerController;
use App\Jobs\Vetmanager\SyncInvoice;
use App\Jobs\Vetmanager\SyncVisit;
use App\Models\Core\Account;
use App\Models\Integrations\Vetmanager\Setting;
use App\Models\Integrations\Vetmanager\Visit;
use App\Models\User;
use App\Services\Vetmanager\VetmanagerWebhookManager;
use App\Services\Vetmanager\WebhookPayloadNormalizer;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class WebhookControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'queue.default' => 'sync',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->boolean('active')->default(false);
        });

        $migration = require database_path('migrations/2026_09_07_120000_create_vetmanager_integration_tables.php');
        $migration->up();
        (require database_path('migrations/2026_12_15_120000_add_vetmanager_invoice_sync.php'))->up();
    }

    public function test_supported_events_are_idempotent_and_do_not_store_the_secret(): void
    {
        Bus::fake();
        $user = $this->user();
        $account = $this->account(active: true);
        $setting = $this->setting($user, $account);

        $first = $this->send($user, $setting, 'admissionAccepted', '1200.00');
        $second = $this->send($user, $setting, 'admissionInvoicesSumChanged', '1500.00');

        $this->assertSame(202, $first->getStatusCode());
        $this->assertSame(202, $second->getStatusCode());
        $this->assertSame(1, Visit::query()->count());

        $visit = Visit::query()->firstOrFail();
        $this->assertSame('admissionInvoicesSumChanged', $visit->event_name);
        $this->assertSame('1500.00', $visit->amount);
        $this->assertSame('***', data_get($visit->event_payload, 'params.dop_param1'));
        Bus::assertDispatchedTimes(SyncVisit::class, 2);
    }

    public function test_rejects_an_invalid_secret_without_persisting_or_dispatching(): void
    {
        Bus::fake();
        $user = $this->user();
        $setting = $this->setting($user, $this->account(active: true));
        $request = $this->request('admissionAccepted', 'invalid-secret', '1200.00');

        $response = app(VetmanagerController::class)->hook(
            $user,
            $request,
            app(WebhookPayloadNormalizer::class),
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, Visit::query()->count());
        Bus::assertNothingDispatched();
    }

    public function test_invoice_mode_dispatches_invoice_events_and_ignores_admissions(): void
    {
        Bus::fake();
        $user = $this->user();
        $setting = $this->setting($user, $this->account(active: true));
        $setting->update([
            'sync_source' => Setting::SOURCE_INVOICES,
            'webhook_id' => '230',
            'webhook_sync_source' => Setting::SOURCE_INVOICES,
        ]);

        $ignored = $this->send($user, $setting, 'admissionAccepted', '1200.00');
        $invoice = $this->send($user, $setting, 'invoiceRun', '1200.00');

        $this->assertSame(202, $ignored->getStatusCode());
        $this->assertSame(202, $invoice->getStatusCode());
        $this->assertSame(0, Visit::query()->count());
        Bus::assertNotDispatched(SyncVisit::class);
        Bus::assertDispatched(SyncInvoice::class, fn (SyncInvoice $job): bool => $job->invoiceId === '123'
            && $job->settingId === $setting->id && $job->accountId === (int) $setting->account_id);
    }

    public function test_reconnection_switches_an_existing_webhook_to_invoice_events(): void
    {
        URL::forceRootUrl('https://app.clevercrm.pro');
        URL::forceScheme('https');
        $setting = $this->setting($this->user(), $this->account(active: true));
        $setting->update(['sync_source' => Setting::SOURCE_INVOICES, 'webhook_id' => '230']);
        $this->assertSame(Setting::SOURCE_ADMISSIONS, $setting->activeSyncSource());
        $this->assertTrue($setting->webhookNeedsConnection());

        Http::preventStrayRequests();
        Http::fake([
            'https://clinic.vetmanager.ru/rest/api/webHook' => Http::response([
                'success' => true, 'data' => ['webHook' => [['id' => '230', 'value' => $setting->webhookUrl()]]],
            ]),
            'https://clinic.vetmanager.ru/rest/api/webHook/230' => Http::response([
                'success' => true, 'data' => ['webHook' => [['id' => '230']]],
            ]),
        ]);

        app(VetmanagerWebhookManager::class)->synchronize($setting);

        $this->assertSame(Setting::SOURCE_INVOICES, $setting->refresh()->activeSyncSource());
        $this->assertFalse($setting->webhookNeedsConnection());
        Http::assertSent(function (ClientRequest $request) use ($setting): bool {
            $payload = json_decode($request->body(), true);

            return $request->method() === 'PUT'
                && ($payload['value'] ?? null) === $setting->webhookUrl()
                && ($payload['dop_param3'] ?? null) === implode(',', Setting::INVOICE_EVENTS);
        });
    }

    public function test_rejects_a_setting_bound_to_an_inactive_amo_account(): void
    {
        Bus::fake();
        $user = $this->user();
        $setting = $this->setting($user, $this->account(active: false));

        $response = app(VetmanagerController::class)->hook(
            $user,
            $this->request('admissionAccepted', (string) $setting->webhook_secret, '1200.00'),
            app(WebhookPayloadNormalizer::class),
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, Visit::query()->count());
        Bus::assertNothingDispatched();
    }

    public function test_connection_action_installs_and_then_checks_the_vetmanager_webhook(): void
    {
        URL::forceRootUrl('https://app.clevercrm.pro');
        URL::forceScheme('https');
        $user = $this->user();
        $setting = $this->setting($user, $this->account(active: true));
        Http::preventStrayRequests();
        Http::fake([
            'https://clinic.vetmanager.ru/rest/api/clinics' => Http::response([
                'success' => true,
                'data' => ['clinics' => [['time_zone' => 'Asia/Yekaterinburg']]],
            ]),
            'https://clinic.vetmanager.ru/rest/api/webHook' => Http::sequence()
                ->push(['success' => true, 'data' => ['webHook' => []]])
                ->push(['success' => true, 'data' => ['webHook' => [['id' => '230']]]])
                ->push(['success' => true, 'data' => ['webHook' => [[
                    'id' => '230',
                    'value' => $setting->webhookUrl(),
                    'is_active' => 1,
                ]]]]),
        ]);

        $page = new class extends EditVetmanager
        {
            public function vetmanagerConnectionAction(): Action
            {
                return parent::vetmanagerConnectionAction();
            }

            public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void {}

            public function refreshFormData(array $statePaths): void {}
        };
        $page->record = $setting;
        $action = $page->vetmanagerConnectionAction();

        $this->assertSame('Подключить Ветменеджер', $action->getLabel());
        $action->call();

        $this->assertSame('230', $setting->refresh()->webhook_id);
        $this->assertSame('Asia/Yekaterinburg', $setting->timezone);
        $this->assertSame('Проверить Ветменеджер', $action->getLabel());
        Http::assertSent(function (ClientRequest $request) use ($setting): bool {
            if ($request->method() !== 'POST') {
                return false;
            }

            $payload = json_decode($request->body(), true);

            return $request->hasHeader('Content-Type', 'text/plain')
                && str_ends_with((string) ($payload['value'] ?? ''), '/api/vetmanager/hook/user-uuid')
                && ($payload['dop_param1'] ?? null) === $setting->webhook_secret
                && ($payload['dop_param3'] ?? null) === implode(',', Setting::WEBHOOK_EVENTS)
                && ($payload['is_active'] ?? null) === 1;
        });

        $action->call();

        Notification::assertNotified('Вебхук Ветменеджера активен');
        $this->assertSame(['GET', 'GET', 'POST', 'GET'], Http::recorded()->map(
            fn (array $exchange): string => $exchange[0]->method(),
        )->all());
    }

    private function send(User $user, Setting $setting, string $event, string $amount): JsonResponse
    {
        return app(VetmanagerController::class)->hook(
            $user,
            $this->request($event, (string) $setting->webhook_secret, $amount),
            app(WebhookPayloadNormalizer::class),
        );
    }

    private function request(string $event, string $secret, string $amount): Request
    {
        return Request::create('/api/vetmanager/hook/user-uuid', 'POST', [
            'name' => $event,
            'data' => [
                'id' => '123',
                'client_id' => '45',
                'patient_id' => '67',
                'status' => 'accepted',
                'admission_date' => '2026-09-10 12:00:00',
                'invoices_sum' => $amount,
            ],
            'params' => ['dop_param1' => $secret],
        ]);
    }

    private function user(): User
    {
        DB::table('users')->insert(['id' => 1, 'uuid' => 'user-uuid']);

        return User::query()->findOrFail(1);
    }

    private function account(bool $active): Account
    {
        $account = new Account;
        $account->forceFill(['id' => 10, 'active' => $active])->save();

        return Account::query()->findOrFail(10);
    }

    private function setting(User $user, Account $account): Setting
    {
        return Setting::query()->create([
            'active' => true,
            'base_url' => 'clinic.vetmanager.ru',
            'api_key' => 'test-key',
            'timezone' => 'Europe/Moscow',
            'pipelines' => [100],
            'target_status' => '100.200',
            'status_id_wait' => '100.200',
            'status_id_confirm' => '100.250',
            'status_id_came' => '100.300',
            'status_id_cancel' => '100.400',
            'status_id_delete' => '100.500',
            'user_id' => $user->id,
            'account_id' => $account->id,
        ]);
    }
}
