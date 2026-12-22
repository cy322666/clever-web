<?php

namespace Tests\Feature\Integrations;

use App\Http\Middleware\Api\StoreApiRequest;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Core\PlatformTechnicalMonitor;
use App\Services\Distribution\WidgetConnection;
use App\Services\Integrations\IntegrationReturnTarget;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AmoCrmDistributionLifecycleRoutesTest extends TestCase
{
    public function test_incomplete_callbacks_cannot_start_installation_or_disconnect(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['alerts.enabled' => false]);

        foreach (['GET', 'POST'] as $method) {
            $this->json($method, '/api/amocrm/install/distribution', [
                'code' => 'test-only-code', 'referer' => 'example.amocrm.ru',
            ])->assertRedirectContains('amocrm_auth=error')
                ->assertRedirectContains('amocrm_auth_status=422');

            $this->json($method, '/api/amocrm/off/distribution', [
                'client_id' => 'distribution-test-client', 'account_id' => 101,
            ])->assertForbidden();
        }

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_install_saves_the_verified_crm_id_without_replacing_a_shared_connection(): void
    {
        $this->prepareCallback();
        DB::table('accounts')->insert([
            'user_id' => 1, 'widget' => 'default', 'subdomain' => 'acme', 'zone' => 'ru',
            'active' => true, 'refresh_token' => 'platform-refresh',
        ]);
        $before = DB::table('accounts')->where('widget', 'default')->first();
        $this->fakeGrant(['id' => 321, 'subdomain' => 'acme']);

        $this->installCallback()->assertRedirectContains('amocrm_auth=success');

        $this->assertEquals($before, DB::table('accounts')->where('widget', 'default')->first());
        $this->assertDatabaseHas('accounts', [
            'widget' => 'distribution', 'user_id' => 1, 'active' => true, 'amo_account_id' => 321,
            'subdomain' => 'acme', 'refresh_token' => 'new-refresh', 'code' => null,
        ]);
        $this->assertSame('distribution', WidgetConnection::forAmoAccount(321)?->widget);
        Http::assertSent(fn ($request) => $request->url() === 'https://acme.amocrm.ru/api/v4/account'
            && $request->hasHeader('Authorization', 'Bearer new-access'));
        Http::assertSentCount(2);
    }

    public function test_reconnecting_a_legacy_slot_fills_the_id_in_place(): void
    {
        $this->prepareCallback();
        $this->createConnection(null);
        $this->fakeGrant(['id' => 321, 'subdomain' => 'acme']);

        $this->installCallback('POST')->assertRedirectContains('amocrm_auth=success');

        $this->assertDatabaseCount('accounts', 1);
        $this->assertSame(17, WidgetConnection::forAmoAccount(321)?->id);
        $this->assertDatabaseHas('accounts', ['id' => 17, 'access_token' => 'new-access', 'amo_account_id' => 321]);
    }

    #[DataProvider('invalidIdentities')]
    public function test_failed_verification_preserves_the_existing_connection(array $identity, int $status): void
    {
        $this->prepareCallback();
        $this->createConnection(321);
        $before = DB::table('accounts')->first();
        $this->fakeGrant($identity, $status);

        $this->installCallback()->assertRedirectContains('amocrm_auth=error');

        $this->assertDatabaseCount('accounts', 1);
        $this->assertEquals($before, DB::table('accounts')->first());
        Mail::assertNothingOutgoing();
        Artisan::shouldNotHaveReceived('call');
    }

    public static function invalidIdentities(): array
    {
        return [
            'missing id' => [['subdomain' => 'acme'], 200],
            'invalid id' => [['id' => 0, 'subdomain' => 'acme'], 200],
            'different domain' => [['id' => 321, 'subdomain' => 'other'], 200],
            'different account' => [['id' => 322, 'subdomain' => 'acme'], 200],
            'account API unavailable' => [[], 503],
        ];
    }

    public function test_an_id_owned_by_someone_else_cannot_be_claimed(): void
    {
        $this->prepareCallback();
        DB::table('accounts')->insert([
            'user_id' => 2, 'widget' => 'default', 'subdomain' => 'previous-name', 'amo_account_id' => 321,
        ]);
        $this->fakeGrant(['id' => 321, 'subdomain' => 'acme']);

        $this->installCallback()->assertRedirectContains('amocrm_auth_status=409');

        $this->assertDatabaseMissing('accounts', ['widget' => 'distribution']);
        $this->assertDatabaseHas('accounts', ['user_id' => 2, 'amo_account_id' => 321]);
    }

    private function prepareCallback(): void
    {
        config([
            'database.default' => 'distribution_oauth_test',
            'database.connections.distribution_oauth_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'services.amocrm.widgets.distribution' => [
                'client_id' => 'distribution-test-client', 'client_secret' => 'fixture-secret',
                'redirect_uri' => 'https://platform.example/api/amocrm/install/distribution',
            ],
            'widget_lifecycle.telegram.token' => null, 'alerts.enabled' => false,
        ]);
        DB::purge('distribution_oauth_test');
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid');
            $table->string('email');
            $table->boolean('active')->default(true);
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('amo_account_id')->nullable();
            $table->string('widget');
            $table->boolean('active')->default(false);
            foreach (['subdomain', 'zone', 'code', 'client_id', 'client_secret', 'redirect_uri', 'access_token', 'refresh_token'] as $field) {
                $table->string($field)->nullable();
            }
            $table->integer('created_at')->nullable();
            $table->integer('expires_in')->nullable();
            $table->unique(['user_id', 'widget']);
            $table->unique(['amo_account_id', 'widget']);
        });
        DB::table('users')->insert(['id' => 1, 'uuid' => '89ef3b75-94cf-49c8-903f-ad4fbaf2d835', 'email' => 'one@example.test']);
        $this->withoutMiddleware(StoreApiRequest::class);
        Http::preventStrayRequests();
        Notification::fake();
        Queue::fake();
        Mail::fake();
        Artisan::spy();
        $this->mock(WidgetSubscriptionAccessService::class)->shouldReceive('ensureTrialForWidget')->andReturnNull();
        $this->mock(IntegrationReturnTarget::class)->shouldReceive('forUser')->andReturn('/panel');
        $this->app->instance(PlatformTechnicalMonitor::class, $this->createMock(PlatformTechnicalMonitor::class));
    }

    private function createConnection(?int $id): void
    {
        DB::table('accounts')->insert([
            'id' => 17, 'user_id' => 1, 'widget' => 'distribution', 'subdomain' => 'acme', 'zone' => 'ru',
            'amo_account_id' => $id, 'active' => true, 'access_token' => 'old-access', 'refresh_token' => 'old-refresh',
        ]);
    }

    private function fakeGrant(array $identity, int $status = 200): void
    {
        Http::fake([
            'https://acme.amocrm.ru/oauth2/access_token' => Http::response([
                'access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 86400,
            ]),
            'https://acme.amocrm.ru/api/v4/account' => Http::response($identity, $status),
        ]);
    }

    private function installCallback(string $method = 'GET'): TestResponse
    {
        return $this->json($method, '/api/amocrm/install/distribution', [
            'code' => 'one-time-code', 'referer' => 'acme.amocrm.ru', 'client_id' => 'distribution-test-client',
            'state' => base64_encode(json_encode(['user_uuid' => DB::table('users')->value('uuid'), 'widget' => 'distribution'])),
            'account_id' => 999, // The callback parameter is not proof of the account identity.
        ]);
    }
}
