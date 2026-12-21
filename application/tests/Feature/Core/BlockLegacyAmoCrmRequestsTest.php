<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\Api\BlockLegacyAmoCrmRequests;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BlockLegacyAmoCrmRequestsTest extends TestCase
{
    #[DataProvider('legacyRoutes')]
    public function test_legacy_routes_are_disabled(string $name): void
    {
        $route = app(Router::class)->getRoutes()->getByName($name);

        $this->assertNotNull($route);
        $this->assertContains(BlockLegacyAmoCrmRequests::class, $route->gatherMiddleware());
    }

    public static function legacyRoutes(): array
    {
        return array_map(fn (string $name): array => [$name], [
            'amocrm.distribution.index',
            'distribution.hook',
        ]);
    }

    public function test_request_is_stopped_before_the_controller(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\Api\StoreApiRequest::class);
        $this->getJson(route('amocrm.workflows.manual-buttons.index'))->assertForbidden();
        $this->postJson(route('amocrm.distribution.digital-pipeline'), ['lead_id' => 1, 'queue_uuid' => 'old'])->assertForbidden();
    }

    public function test_signed_webhooks_remain_available(): void
    {
        foreach ([
            'amocrm.workflows.hook',
            'workflows.webhook',
            'amocrm.workflows.manual-buttons.digital-pipeline',
            'amocrm.workflows.digital-pipeline',
        ] as $name) {
            $route = app(Router::class)->getRoutes()->getByName($name);

            $this->assertNotNull($route);
            $this->assertNotContains(BlockLegacyAmoCrmRequests::class, $route->gatherMiddleware());
        }
    }
}
