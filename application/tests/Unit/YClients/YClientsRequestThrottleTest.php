<?php

namespace Tests\Unit\YClients;

use App\Services\YClients\YClientsRequestThrottle;
use App\Services\YClients\RequestDeferredException;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class YClientsRequestThrottleTest extends TestCase
{
    private mixed $previousContainer;
    private mixed $previousFacadeApplication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $app = new Container;
        Facade::clearResolvedInstances();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        \Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_waiting_worker_rechecks_a_new_cooldown_without_reserving_a_future_slot(): void
    {
        $limiter = $this->limiter([350, 2000, 0]);
        $limiter->acquire();
        $this->assertSame([350, 2000], $limiter->sleeps);
        $this->assertCount(3, $limiter->evaluations);
        foreach ($limiter->evaluations as $call) {
            $this->assertSame(YClientsRequestThrottle::ACQUIRE_SCRIPT, $call[0]);
            $this->assertSame($limiter->keys(), $call[1]);
            $this->assertSame([350], $call[2]);
        }
    }

    public function test_queue_context_defers_cooldown_without_sleeping_but_keeps_normal_pacing(): void
    {
        $limiter = $this->limiter([350, 5000]);
        try {
            \App\Services\YClients\RecordSyncContext::run(fn () => $limiter->acquire());
            $this->fail('Expected cooldown deferral.');
        } catch (RequestDeferredException $error) {
            $this->assertSame(5, $error->retryAfterSeconds);
        }
        $this->assertSame([350], $limiter->sleeps);
    }

    public function test_long_shared_cooldown_fails_before_http_instead_of_ignoring_the_budget(): void
    {
        $limiter = $this->limiter([60000]);
        try {
            $limiter->acquire();
            $this->fail('A long cooldown must not be bypassed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Request not sent', $e->getMessage());
            $this->assertSame([], $limiter->sleeps);
        }
    }

    #[DataProvider('invalidAdmissions')]
    public function test_malformed_redis_result_fails_closed(mixed $result): void
    {
        $this->expectException(RuntimeException::class);
        $this->limiter([$result])->acquire();
    }

    public static function invalidAdmissions(): array
    {
        return [[null], [false], [-1], ['-1'], ['not-a-wait'], [['wait' => 350]], [0.5]];
    }

    public function test_redis_failure_does_not_fall_back_to_per_process_admission_or_expose_credentials(): void
    {
        $redis = \Mockery::mock(\Illuminate\Redis\RedisManager::class);
        $redis->shouldReceive('connection')->once()->with('amocrm_throttle')
            ->andThrow(new RuntimeException('redis://private-user:secret@private-host'));
        Redis::swap($redis);
        try {
            (new YClientsRequestThrottle)->acquire();
            $this->fail('Redis is mandatory.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Request not sent', $e->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function test_all_instances_share_both_ip_budget_keys_in_one_redis_cluster_slot(): void
    {
        $a = (new YClientsRequestThrottle)->keys();
        $this->assertSame($a, (new YClientsRequestThrottle)->keys());
        $this->assertCount(2, array_unique($a));
        foreach ($a as $key) {
            $this->assertStringContainsString('{outbound-ip}', $key);
        }
    }

    #[DataProvider('retryAfterValues')]
    public function test_retry_after_is_published_as_a_shared_duration_or_redis_clock_http_date(?string $header, array $expected): void
    {
        $limiter = $this->limiter([1]);
        $limiter->cooldown($header);
        $this->assertSame([[YClientsRequestThrottle::COOLDOWN_SCRIPT, [$limiter->keys()[1]], $expected]], $limiter->evaluations);
    }

    public static function retryAfterValues(): array
    {
        return [
            'seconds' => ['12', [12000, 0]],
            'long delay is retained' => ['3600', [3600000, 0]],
            'zero remains explicit (Lua retains safe minimum)' => ['0', [0, 0]],
            'HTTP date uses Redis time, not PHP wall clock' => ['Tue, 01 Jan 2030 00:00:00 GMT', [1893456000000, 1]],
            'missing header' => [null, [2000, 0]],
            'relative date is rejected' => ['next week', [2000, 0]],
            'malformed number is rejected' => ['12x', [2000, 0]],
        ];
    }

    public function test_malformed_cooldown_result_is_not_acknowledged(): void
    {
        $this->expectException(RuntimeException::class);
        $this->limiter(['1x'])->cooldown('10');
    }

    public function test_retry_reserves_a_job_slot_and_retains_retry_after_without_publishing_a_cooldown(): void
    {
        $limiter = $this->limiter([3600]);
        $error = new RequestException(new Response(new PsrResponse(429, ['Retry-After' => '3600'])));
        $this->assertSame(3600, $limiter->retryDelay($error, 60));
        $this->assertSame([[YClientsRequestThrottle::RETRY_SCRIPT,
            ['yclients:throttle:{outbound-ip}:retry-next', $limiter->keys()[1]],
            [60000, 3600000, 0, 2000],
        ]], $limiter->evaluations);
    }

    public function test_waiting_does_not_extend_the_shared_cooldown_again(): void
    {
        $limiter = $this->limiter([120]);
        $this->assertSame(120, $limiter->retryDelay(new RequestDeferredException('waiting', 120)));
        $this->assertSame([120000, 2000, 0, 2000], $limiter->evaluations[0][2]);
    }

    public function test_failed_scheduler_retains_retry_after_and_admission_remains_fail_closed(): void
    {
        $limiter = $this->limiter([]);
        $error = new RequestException(new Response(new PsrResponse(429, ['Retry-After' => '3600'])));
        $this->assertSame(3600, $limiter->retryDelay($error));
        $this->assertTrue(YClientsRequestThrottle::shouldDefer(new RequestDeferredException('not sent')));
        $this->assertTrue(YClientsRequestThrottle::shouldDefer($error));
        $this->assertTrue(YClientsRequestThrottle::shouldDefer(new RuntimeException('SDK rate limit', 429)));
        $this->assertFalse(YClientsRequestThrottle::shouldDefer(new RuntimeException('Invalid settings')));
        $this->assertFalse(YClientsRequestThrottle::shouldDefer(new RequestException(new Response(new PsrResponse(403)))));
    }

    public function test_http_date_is_retained_by_the_retry_scheduler(): void
    {
        $limiter = $this->limiter([120]);
        $error = new RequestException(new Response(new PsrResponse(429, ['Retry-After' => 'Tue, 01 Jan 2030 00:00:00 GMT'])));
        $limiter->retryDelay($error);
        $this->assertSame([30000, 1893456000000, 1, 2000], $limiter->evaluations[0][2]);
    }

    public function test_json_wait_is_used_by_both_http_cooldown_and_job_retry(): void
    {
        $message = "\u{0447}\u{0435}\u{0440}\u{0435}\u{0437} 91 \u{0441}\u{0435}\u{043A}\u{0443}\u{043D}\u{0434}\u{0443}.";
        $response = new Response(new PsrResponse(429, [], json_encode(['meta' => ['message' => $message]])));
        $limiter = $this->limiter([1, 91]);

        $this->assertSame('91', $limiter->responseRetryAfter($response));
        $limiter->cooldown($limiter->responseRetryAfter($response));
        $this->assertSame(91, $limiter->retryDelay(new RequestException($response)));
        $this->assertSame([91000, 0], $limiter->evaluations[0][2]);
        $this->assertSame([30000, 91000, 0, 2000], $limiter->evaluations[1][2]);
    }

    public function test_retry_after_header_has_precedence_over_json_message(): void
    {
        $message = "\u{0447}\u{0435}\u{0440}\u{0435}\u{0437} 91 \u{0441}\u{0435}\u{043A}\u{0443}\u{043D}\u{0434}";
        $response = new Response(new PsrResponse(429, ['Retry-After' => '120'], json_encode(['meta' => ['message' => $message]])));
        $this->assertSame('120', $this->limiter([])->responseRetryAfter($response));
    }

    public function test_unrecognized_or_non_rate_limit_json_does_not_invent_a_wait(): void
    {
        $limiter = $this->limiter([]);
        foreach ([['message' => 'invalid'], ['message' => ['seconds' => 91]], []] as $meta) {
            $response = new Response(new PsrResponse(429, [], json_encode(['meta' => $meta])));
            $this->assertNull($limiter->responseRetryAfter($response));
        }
        $this->assertNull($limiter->responseRetryAfter(new Response(new PsrResponse(429, [], '<html>busy</html>'))));
        $message = "\u{0447}\u{0435}\u{0440}\u{0435}\u{0437} 91 \u{0441}\u{0435}\u{043A}\u{0443}\u{043D}\u{0434}";
        $this->assertNull($limiter->responseRetryAfter(new Response(new PsrResponse(403, [], json_encode(['meta' => ['message' => $message]])))));
    }

    private function limiter(array $results): YClientsRequestThrottle
    {
        return new class($results) extends YClientsRequestThrottle
        {
            public array $sleeps = [];
            public array $evaluations = [];
            private int $clock = 0;

            public function __construct(private array $results) {}

            protected function jitterSeconds(): int
            {
                return 0;
            }

            protected function evaluate(string $script, array $keys, array $arguments): mixed
            {
                $this->evaluations[] = [$script, $keys, $arguments];
                if ($this->results === []) {
                    throw new RuntimeException('Unexpected extra Redis evaluation.');
                }
                return array_shift($this->results);
            }

            protected function milliseconds(): int
            {
                return $this->clock;
            }

            protected function sleepMilliseconds(int $milliseconds): void
            {
                $this->sleeps[] = $milliseconds;
                $this->clock += $milliseconds;
            }
        };
    }
}
