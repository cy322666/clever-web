<?php

namespace Tests\Unit\YClients;

use App\Services\YClients\YClientsRequestThrottle;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\LocalThrottleRedis;

class YClientsRequestThrottleRedisTest extends TestCase
{
    private string $socketPath;
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->socketPath = (string) getenv('YCLIENTS_THROTTLE_TEST_REDIS_SOCKET');
        if ($this->socketPath === '' || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires explicit disposable Redis Unix socket and pcntl.');
        }
        $this->prefix = 'yclients-test:'.bin2hex(random_bytes(8));
    }

    public function test_eight_processes_reserve_sixty_four_distinct_retry_slots(): void
    {
        $pids = [];
        // Observe the reserved slot within the same atomic script, without modifying production Lua.
        $script = 'local delay = (function() '.YClientsRequestThrottle::RETRY_SCRIPT.
            " end)() return {delay, redis.call('GET', KEYS[1])}";
        for ($worker = 0; $worker < 8; $worker++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                try {
                    $redis = new LocalThrottleRedis($this->socketPath);
                    for ($i = 0; $i < 8; $i++) {
                        $slot = $redis->command('EVAL', $script, 2,
                            $this->prefix.':retry', $this->prefix.':cooldown', 30000, 2000, 0, 2000);
                        $redis->command('RPUSH', $this->prefix.':slots', $slot[1]);
                        $redis->command('EXPIRE', $this->prefix.':slots', 300);
                    }
                    exit(0);
                } catch (\Throwable $error) {
                    fwrite(STDERR, $error->getMessage()."\n");
                    exit(1);
                }
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status));
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        $redis = new LocalThrottleRedis($this->socketPath);
        $slots = array_map('intval', $redis->command('LRANGE', $this->prefix.':slots', 0, -1));
        sort($slots);
        $this->assertCount(64, $slots);
        for ($i = 1; $i < count($slots); $i++) {
            $this->assertGreaterThanOrEqual(2000, $slots[$i] - $slots[$i - 1]);
        }
        $this->assertGreaterThanOrEqual(126000, end($slots) - $slots[0]);
    }

    public function test_retry_after_is_shared_and_waiting_jobs_do_not_push_cooldown_forever(): void
    {
        $redis = new LocalThrottleRedis($this->socketPath);
        $keys = [$this->prefix.':retry', $this->prefix.':cooldown'];
        $this->limiter($redis)->cooldown('120');
        $delay = $redis->command('EVAL', YClientsRequestThrottle::RETRY_SCRIPT, 2, ...[...$keys, 30000, 120000, 0, 2000]);
        $this->assertSame(120, $delay);
        $cooldown = $redis->command('GET', $keys[1]);
        $next = $redis->command('EVAL', YClientsRequestThrottle::RETRY_SCRIPT, 2, ...[...$keys, 30000, 2000, 0, 2000]);
        $this->assertGreaterThanOrEqual(121, $next);
        $this->assertSame($cooldown, $redis->command('GET', $keys[1]));
        $this->assertGreaterThan(119000, $redis->command('EVAL', YClientsRequestThrottle::ACQUIRE_SCRIPT, 2,
            $this->prefix.':http-next', $keys[1], 350));
    }

    public function test_bulk_scheduling_does_not_block_http_and_http_admission_remains_shared(): void
    {
        $redis = new LocalThrottleRedis($this->socketPath);
        $redis->command('EVAL', YClientsRequestThrottle::RETRY_SCRIPT, 2,
            $this->prefix.':retry', $this->prefix.':cooldown', 1000, 2000, 0, 2000);
        $this->assertNull($redis->command('GET', $this->prefix.':cooldown'));
        $keys = [$this->prefix.':http-next', $this->prefix.':cooldown'];
        $this->assertSame(0, $redis->command('EVAL', YClientsRequestThrottle::ACQUIRE_SCRIPT, 2, ...[...$keys, 350]));
        $wait = $redis->command('EVAL', YClientsRequestThrottle::ACQUIRE_SCRIPT, 2, ...[...$keys, 350]);
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(350, $wait);
    }

    public function test_job_backoff_does_not_block_other_http_requests(): void
    {
        $redis = new LocalThrottleRedis($this->socketPath);
        $limiter = $this->limiter($redis);
        $error = new RequestException(new Response(new PsrResponse(429)));

        $this->assertSame(300, $limiter->retryDelay($error, 300));
        $this->assertNull($redis->command('GET', $limiter->keys()[1]));
        $this->assertSame(0, $redis->command('EVAL', YClientsRequestThrottle::ACQUIRE_SCRIPT, 2,
            ...[...$limiter->keys(), 350]));
    }

    public function test_job_backoff_does_not_extend_the_native_api_retry_after(): void
    {
        $redis = new LocalThrottleRedis($this->socketPath);
        $limiter = $this->limiter($redis);
        $limiter->cooldown('8');
        $cooldown = $redis->command('GET', $limiter->keys()[1]);
        $error = new RequestException(new Response(new PsrResponse(429, ['Retry-After' => '8'])));

        $this->assertSame(300, $limiter->retryDelay($error, 300));
        $this->assertSame($cooldown, $redis->command('GET', $limiter->keys()[1]));
        $wait = $redis->command('EVAL', YClientsRequestThrottle::ACQUIRE_SCRIPT, 2,
            ...[...$limiter->keys(), 350]);
        $this->assertGreaterThan(7000, $wait);
        $this->assertLessThanOrEqual(8000, $wait);
    }

    public function test_amocrm_sdk_429_does_not_publish_a_yclients_cooldown(): void
    {
        $redis = new LocalThrottleRedis($this->socketPath);
        $limiter = $this->limiter($redis);

        $this->assertSame(300, $limiter->retryDelay(new RuntimeException('amoCRM rate limit', 429), 300));
        $this->assertNull($redis->command('GET', $limiter->keys()[1]));
        $this->assertSame(0, $redis->command('EVAL', YClientsRequestThrottle::ACQUIRE_SCRIPT, 2,
            ...[...$limiter->keys(), 350]));
    }

    public function test_json_only_retry_after_is_preserved_without_extending_it_to_job_backoff(): void
    {
        $redis = new LocalThrottleRedis($this->socketPath);
        $limiter = $this->limiter($redis);
        $message = "\u{0447}\u{0435}\u{0440}\u{0435}\u{0437} 91 \u{0441}\u{0435}\u{043A}\u{0443}\u{043D}\u{0434}\u{0443}.";
        $response = new Response(new PsrResponse(429, [], json_encode(['meta' => ['message' => $message]])));
        $limiter->cooldown($limiter->responseRetryAfter($response));
        $cooldown = $redis->command('GET', $limiter->keys()[1]);
        $this->assertSame(300, $limiter->retryDelay(new RequestException($response), 300));
        $this->assertSame($cooldown, $redis->command('GET', $limiter->keys()[1]));
        $wait = $redis->command('EVAL', YClientsRequestThrottle::ACQUIRE_SCRIPT, 2,
            ...[...$limiter->keys(), 350]);
        $this->assertGreaterThan(90000, $wait);
        $this->assertLessThanOrEqual(91000, $wait);
    }

    private function limiter(LocalThrottleRedis $redis): YClientsRequestThrottle
    {
        return new class($redis, $this->prefix) extends YClientsRequestThrottle
        {
            public function __construct(private LocalThrottleRedis $redis, private string $prefix) {}

            public function keys(): array
            {
                return [$this->prefix.':http-next', $this->prefix.':cooldown'];
            }

            protected function jitterSeconds(): int
            {
                return 0;
            }

            protected function evaluate(string $script, array $keys, array $arguments): mixed
            {
                $keys[0] = str_replace('yclients:throttle:{outbound-ip}:retry-next', $this->prefix.':retry', $keys[0]);

                return $this->redis->command('EVAL', $script, count($keys), ...[...$keys, ...$arguments]);
            }
        };
    }
}
