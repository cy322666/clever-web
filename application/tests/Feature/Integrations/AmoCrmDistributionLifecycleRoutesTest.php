<?php

namespace Tests\Feature\Integrations;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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
}
