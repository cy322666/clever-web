<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\Api\StoreApiRequest;
use App\Models\Core\ApiRequest;
use App\Support\ApiRequestPath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\WorkflowCanvasDatabase;
use Tests\TestCase;

class ApiRequestSecretRedactionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowCanvasDatabase::prepare();
        $migration = glob(database_path('migrations/*_create_api_requests_table.php'))[0];
        (require $migration)->up();
    }

    public function test_webhook_credentials_are_not_logged_and_the_request_is_unchanged(): void
    {
        foreach (ApiRequestPath::SIGNED_WEBHOOKS as $prefix) {
            $request = Request::create($prefix.'42/synthetic-secret?signature=synthetic-query', 'POST');

            $before = ApiRequest::query()->count();
            $response = (new StoreApiRequest)->handle($request, function (Request $incoming) use ($prefix) {
                $this->assertSame(ltrim($prefix, '/').'42/synthetic-secret', $incoming->path());

                return response('', 202);
            });

            $this->assertDatabaseCount('api_requests', $before);
            (new StoreApiRequest)->terminate($request, $response);
            $this->assertDatabaseCount('api_requests', $before + 1);
            (new StoreApiRequest)->terminate($request, $response);
            $this->assertDatabaseCount('api_requests', $before + 1);

            $entry = ApiRequest::query()->latest('id')->firstOrFail();
            $this->assertSame(202, $entry->status_code);
            $this->assertSame($prefix.'42/[redacted]', $entry->path);
            $this->assertSame('***', $entry->query_params['signature']);
        }
    }

    public function test_termination_skips_shared_oauth_callback(): void
    {
        $request = Request::create('/api/amocrm/redirect?state=cm-shared.example&code=hidden');
        $response = (new StoreApiRequest)->handle($request, fn () => response('', 302));
        (new StoreApiRequest)->terminate($request, $response);

        $this->assertDatabaseCount('api_requests', 0);
    }

    public function test_migration_redacts_only_the_secret_segment_and_preserves_other_log_data(): void
    {
        DB::table('api_requests')->insert([
            ['id' => 1, 'method' => 'POST', 'status_code' => 202, 'route_name' => 'workflows.webhook', 'path' => '/api/%77orkflows/webhook/42/synthetic-secret'],
            ['id' => 2, 'method' => 'POST', 'status_code' => 403, 'route_name' => null, 'path' => '/api/sqns/hook/account/synthetic-secret/'],
            ['id' => 3, 'method' => 'POST', 'status_code' => 202, 'route_name' => 'yclients.hook', 'path' => '/api/yclients/hook/account'],
        ]);

        $migration = require database_path('migrations/2026_11_29_120000_redact_signed_webhooks_in_api_requests.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('api_requests', ['id' => 1, 'path' => '/api/workflows/webhook/42/[redacted]', 'status_code' => 202]);
        $this->assertDatabaseHas('api_requests', ['id' => 2, 'path' => '/api/sqns/hook/account/[redacted]', 'status_code' => 403]);
        $this->assertDatabaseHas('api_requests', ['id' => 3, 'path' => '/api/yclients/hook/account']);
    }
}
