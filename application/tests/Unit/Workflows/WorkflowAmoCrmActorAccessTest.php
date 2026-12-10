<?php

namespace Tests\Unit\Workflows;

use App\Models\Core\Account;
use App\Models\User;
use App\Services\amoCRM\AmoAuthFailureNotifier;
use App\Services\amoCRM\AmoCrmRequestThrottle;
use App\Services\Workflows\WorkflowAmoCrmActorAccess;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WorkflowAmoCrmActorAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->mock(AmoAuthFailureNotifier::class)->shouldReceive('clearThrottle');
        $this->mock(AmoCrmRequestThrottle::class)->shouldReceive('acquire');
    }

    public function test_bulk_checks_the_authenticated_users_visibility_for_every_record_type(): void
    {
        Http::fake([
            'https://sample.amocrm.ru/api/v4/users/900' => $this->activeManager(),
            'https://sample.amocrm.ru/api/v4/leads?*' => Http::response(['_embedded' => ['leads' => [['id' => 42], ['id' => 43]]]]),
            'https://sample.amocrm.ru/api/v4/contacts/42' => Http::response(['id' => 42]),
            'https://sample.amocrm.ru/api/v4/companies/42' => Http::response(['id' => 42]),
        ]);

        (new WorkflowAmoCrmActorAccess)->assertCanAccessEntities($this->account(), 900, [
            ['type' => 'lead', 'id' => 42],
            ['type' => 'lead', 'id' => 43],
            ['type' => 'contact', 'id' => 42],
            ['type' => 'company', 'id' => 42],
        ]);

        Http::assertSentCount(4);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
            if (!str_ends_with($request->url(), '/users/900')) {
                $this->assertSame(['900'], $request->header('X-Context-User-ID'));
            }
        }
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return parse_url($request->url(), PHP_URL_PATH) === '/api/v4/leads' && $query['filter']['id'] === ['42', '43'];
        });
    }

    public function test_single_record_fallback_checks_visibility_when_list_filtering_is_unavailable(): void
    {
        Http::fake([
            'https://sample.amocrm.ru/api/v4/users/900' => $this->activeManager(),
            'https://sample.amocrm.ru/api/v4/contacts?*' => Http::response([], 402),
            'https://sample.amocrm.ru/api/v4/contacts/42' => Http::response(['id' => 42]),
            'https://sample.amocrm.ru/api/v4/contacts/43' => Http::response(['id' => 43]),
        ]);

        (new WorkflowAmoCrmActorAccess)->assertCanAccessEntities($this->account(), 900, [
            ['type' => 'contact', 'id' => 42],
            ['type' => 'contact', 'id' => 43],
        ]);

        Http::assertSentCount(4);
        foreach (Http::recorded() as [$request]) {
            if (!str_ends_with($request->url(), '/users/900')) {
                $this->assertSame(['900'], $request->header('X-Context-User-ID'));
            }
        }
    }

    public function test_missing_access_to_one_record_rejects_the_whole_selection(): void
    {
        Http::fake([
            'https://sample.amocrm.ru/api/v4/users/900' => $this->activeManager(),
            'https://sample.amocrm.ru/api/v4/leads?*' => Http::response(['_embedded' => ['leads' => [['id' => 42]]]]),
            'https://sample.amocrm.ru/api/v4/leads/43' => Http::response(['title' => 'internal provider details'], 403),
        ]);

        try {
            (new WorkflowAmoCrmActorAccess)->assertCanAccessEntities($this->account(), 900, [
                ['type' => 'lead', 'id' => 42],
                ['type' => 'lead', 'id' => 43],
            ]);
            $this->fail('The selected records must all be visible.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
            $this->assertStringNotContainsString('internal provider details', $error->getMessage());
        }

        Http::assertSentCount(3);
    }

    public function test_rejects_an_oauth_grant_without_administrator_scope_before_checking_entities(): void
    {
        Http::fake(['https://sample.amocrm.ru/api/v4/users/900' => Http::response([], 403)]);

        try {
            (new WorkflowAmoCrmActorAccess)->assertCanAccessEntities($this->account(), 900, [['type' => 'lead', 'id' => 42]]);
            $this->fail('Context rights require an administrator-granted token.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }

        Http::assertSentCount(1);
    }

    public function test_pipeline_configuration_requires_an_active_administrator_from_this_account(): void
    {
        Http::fake(['https://sample.amocrm.ru/api/v4/users/900' => Http::sequence()
            ->push(['id' => 900, 'rights' => ['is_active' => true, 'is_admin' => true]])
            ->push(['id' => 900, 'rights' => ['is_active' => false, 'is_admin' => true]])
            ->push(['id' => 900, 'rights' => ['is_active' => true, 'is_admin' => false]])
            ->push(['id' => 901, 'rights' => ['is_active' => true, 'is_admin' => true]]),
        ]);
        $access = new WorkflowAmoCrmActorAccess;
        $access->assertCanConfigureDigitalPipeline($this->account(), 900);

        foreach (range(1, 3) as $ignored) {
            try {
                $access->assertCanConfigureDigitalPipeline($this->account(), 900);
                $this->fail('Expected an active administrator from the authenticated account.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }

        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('X-Context-User-ID'));
    }

    public function test_provider_failure_does_not_expose_its_response(): void
    {
        Http::fake([
            'https://sample.amocrm.ru/api/v4/users/900' => $this->activeManager(),
            'https://sample.amocrm.ru/api/v4/leads/42' => Http::response(['title' => 'internal provider details'], 503),
        ]);

        try {
            (new WorkflowAmoCrmActorAccess)->assertCanAccessEntities($this->account(), 900, [['type' => 'lead', 'id' => 42]]);
            $this->fail('Expected a temporary error.');
        } catch (HttpException $error) {
            $this->assertSame(503, $error->getStatusCode());
            $this->assertStringNotContainsString('internal provider details', $error->getMessage());
        }
    }

    private function activeManager(): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['id' => 900, 'rights' => ['is_active' => true, 'is_admin' => false]]);
    }

    private function account(): Account
    {
        return (new Account)->forceFill([
            'id' => 1, 'user_id' => 1, 'widget' => 'workflows', 'subdomain' => 'sample', 'zone' => 'ru',
            'client_id' => 'test-app', 'client_secret' => 'synthetic-secret',
            'redirect_uri' => 'https://example.test/oauth', 'access_token' => 'synthetic-only',
            'refresh_token' => 'synthetic-refresh', 'active' => true,
        ])->setRelation('user', new User);
    }
}
