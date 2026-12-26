<?php

namespace Tests\Unit\YClients;

use App\Models\Integrations\YClients\Setting;
use App\Services\YClients\RequestDeferredException;
use App\Services\YClients\YClients;
use App\Services\YClients\YClientsRequestThrottle;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class YClientsBranchCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.yclients_lock_store' => 'array', 'services.yclients.api_url' => 'https://yclients.test/api/v1']);
        $this->app->instance(YClientsRequestThrottle::class, $this->getMockBuilder(YClientsRequestThrottle::class)
            ->onlyMethods(['acquire', 'cooldown'])->getMock());
        Http::preventStrayRequests();
    }

    private function client(string $user = 'test-user', string $partner = 'test-partner'): YClients
    {
        return new YClients(new Setting(['user_token' => $user, 'partner_token' => $partner, 'fields_lead' => '[]']));
    }

    private function reply(): array
    {
        return ['success' => true, 'data' => [['id' => 10, 'title' => 'Branch']]];
    }

    public function test_independent_clients_share_one_directory_request(): void
    {
        Http::fake(['yclients.test/*' => Http::response($this->reply())]);
        $this->assertSame('Branch', $this->client()->getBranchTitle('10'));
        $this->assertSame('Branch', $this->client()->getBranchTitle('10'));
        $this->assertNull($this->client()->getBranchTitle('20'));
        Http::assertSentCount(1);
    }

    public function test_credentials_and_api_origin_have_isolated_caches(): void
    {
        Http::fake(['*' => Http::response($this->reply())]);
        $this->client()->getBranches();
        $this->client('other-user')->getBranches();
        $this->client('test-user', 'other-partner')->getBranches();
        config(['services.yclients.api_url' => 'https://other.yclients.test/api/v1']);
        $this->client()->getBranches();
        Http::assertSentCount(4);
        $keys = array_keys(Cache::store('array')->getStore()->all());
        foreach ($keys as $key) {
            $this->assertStringNotContainsString('test-user', $key);
            $this->assertStringNotContainsString('test-partner', $key);
            $this->assertStringNotContainsString('other-user', $key);
        }
    }

    public function test_changing_tokens_also_invalidates_the_instance_cache(): void
    {
        Http::fake(['yclients.test/*' => Http::response($this->reply())]);
        $client = $this->client();
        $client->getBranches();
        $client->setUserToken('new-user')->getBranches();
        $client->setPartnerToken('new-partner')->getBranches();
        Http::assertSentCount(3);
    }

    public function test_successful_empty_directory_is_cached(): void
    {
        Http::fake(['yclients.test/*' => Http::response(['success' => true, 'data' => []])]);
        $this->assertSame([], $this->client()->getBranches());
        $this->assertSame([], $this->client()->getBranches());
        Http::assertSentCount(1);
    }

    public function test_directory_is_refreshed_after_five_minutes(): void
    {
        Http::fake(['yclients.test/*' => Http::response($this->reply())]);
        $this->client()->getBranches();
        $this->travel(301)->seconds();
        try {
            $this->assertSame('Branch', $this->client()->getBranchTitle('10'));
            Http::assertSentCount(2);
        } finally {
            $this->travelBack();
        }
    }

    public function test_429_is_not_cached_and_releases_the_loader_lock(): void
    {
        Http::fake(['yclients.test/*' => Http::sequence()->push(['error' => 'busy'], 429)->push($this->reply())]);
        try {
            $this->client()->getBranches();
            $this->fail('Expected original 429.');
        } catch (RequestException $error) {
            $this->assertSame(429, $error->response->status());
        }
        $this->assertSame('Branch', $this->client()->getBranchTitle('10'));
        $this->assertSame('Branch', $this->client()->getBranchTitle('10'));
        Http::assertSentCount(2);
    }

    public function test_another_loader_defers_without_sending_a_duplicate_request(): void
    {
        $client = $this->client();
        $key = (new ReflectionMethod(YClients::class, 'branchesCacheKey'))->invoke($client);
        $lock = Cache::store('array')->lock($key.':lock', 360);
        $this->assertTrue($lock->get());
        try {
            $client->getBranches();
            $this->fail('Expected deferred branch refresh.');
        } catch (RequestDeferredException $error) {
            $this->assertSame(5, $error->retryAfterSeconds);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_invalid_success_response_is_not_cached_as_an_empty_directory(): void
    {
        Http::fake(['yclients.test/*' => Http::sequence()
            ->push(['success' => false, 'data' => []])
            ->push(['success' => true, 'data' => null])
            ->push($this->reply())]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $this->client()->getBranches();
                $this->fail('Invalid directory must be deferred, not cached.');
            } catch (RequestDeferredException $error) {
                $this->assertSame(30, $error->retryAfterSeconds);
            }
        }
        $this->assertSame('Branch', $this->client()->getBranchTitle('10'));
        Http::assertSentCount(3);
    }

    public function test_five_processes_share_one_cold_directory_fetch(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl.');
        }
        $directory = sys_get_temp_dir().'/yclients-branch-cache-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);
        config(['cache.yclients_lock_store' => 'file', 'cache.stores.file.path' => $directory.'/cache',
            'cache.stores.file.lock_path' => $directory.'/locks']);
        Http::fake(['yclients.test/*' => function () use ($directory) {
            file_put_contents($directory.'/requests', "request\n", FILE_APPEND | LOCK_EX);
            usleep(150000);
            return Http::response($this->reply());
        }]);
        $pids = [];
        try {
            for ($worker = 0; $worker < 5; $worker++) {
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid);
                if ($pid === 0) {
                    try {
                        exit($this->client()->getBranchTitle('10') === 'Branch' ? 0 : 1);
                    } catch (\Throwable) {
                        exit(2);
                    }
                }
                $pids[] = $pid;
            }
            $exitCodes = [];
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
                $exitCodes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            }
            $this->assertSame([0, 0, 0, 0, 0], $exitCodes);
            $this->assertCount(1, file($directory.'/requests'));
        } finally {
            (new Filesystem)->deleteDirectory($directory);
        }
    }
}
