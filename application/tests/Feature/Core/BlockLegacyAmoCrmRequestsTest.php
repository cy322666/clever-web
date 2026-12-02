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
            'amocrm.workflows.manual-buttons.index',
            'amocrm.workflows.manual-buttons.run',
            'amocrm.workflows.manual-buttons.bulk-run',
            'amocrm.workflows.manual-buttons.digital-pipeline',
            'amocrm.distribution.index',
            'amocrm.distribution.digital-pipeline',
            'distribution.hook',
        ]);
    }

    public function test_request_is_stopped_before_the_controller(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\Api\StoreApiRequest::class);
        $this->getJson(route('amocrm.workflows.manual-buttons.index'))->assertForbidden();
    }

    public function test_signed_webhooks_remain_available(): void
    {
        foreach (['amocrm.workflows.hook', 'workflows.webhook'] as $name) {
            $route = app(Router::class)->getRoutes()->getByName($name);

            $this->assertNotNull($route);
            $this->assertNotContains(BlockLegacyAmoCrmRequests::class, $route->gatherMiddleware());
        }
    }
}
