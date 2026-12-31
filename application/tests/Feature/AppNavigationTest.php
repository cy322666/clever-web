<?php

namespace Tests\Feature;

use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\WorkflowAdmin;
use App\Filament\Resources\Core\UserResource;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AppNavigationTest extends TestCase
{
    public function test_sidebar_starts_with_the_signed_in_users_profile_and_keeps_integrations(): void
    {
        $this->actingAs((new User)->forceFill(['id' => 42, 'name' => 'Алексей', 'is_root' => false]));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $items = $this->navigationItems();
        $profileUrl = UserResource::getUrl('view', ['record' => 42]);

        $this->assertSame(['Профиль', 'Интеграции'], $items->map(fn (NavigationItem $item): string => $item->getLabel())->all());
        $this->assertSame([$profileUrl, Dashboard::getUrl()], $items->map(fn (NavigationItem $item): string => $item->getUrl())->all());
        $this->assertSame('heroicon-o-user-circle', $items->first()->getIcon());

        $userMenu = Filament::getUserMenuItems();
        $this->assertNull($userMenu['profile']->getUrl());
        $this->assertArrayHasKey('logout', $userMenu);
    }

    public function test_root_sidebar_keeps_admin_links_without_setup_or_tariffs(): void
    {
        $this->actingAs((new User)->forceFill(['id' => 1, 'is_root' => true]));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $this->assertSame(
            ['Профиль', 'Интеграции', 'Админ потоков'],
            $this->navigationItems()->map(fn (NavigationItem $item): string => $item->getLabel())->all(),
        );
    }

    public function test_profile_highlight_follows_only_the_current_users_record(): void
    {
        $this->actingAs((new User)->forceFill(['id' => 42, 'is_root' => true]));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        foreach ([['view', 42, true], ['edit', 42, true], ['view', 7, false]] as [$page, $record, $active]) {
            $url = UserResource::getUrl($page, ['record' => $record]);
            $route = Route::getRoutes()->match(Request::create($url));
            request()->setRouteResolver(fn () => $route);

            $this->assertSame($active, $this->navigationItems()->first()->isActive(), $url);
        }
    }

    public function test_removed_pages_have_no_routes(): void
    {
        $uris = collect(Route::getRoutes())->map(fn ($route): string => $route->uri())->all();

        $this->assertNotContains('panel/start', $uris);
        $this->assertNotContains('panel/billing/subscription-plans', $uris);
    }

    public function test_workflow_pages_highlight_the_current_section_only(): void
    {
        $this->actingAs((new User)->forceFill(['id' => 1, 'is_root' => true]));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        foreach ([
            route('filament.app.resources.workflow-runs.index') => 'Интеграции',
            route('filament.app.pages.workflow-help') => 'Интеграции',
            WorkflowAdmin::getUrl() => 'Админ потоков',
        ] as $url => $expected) {
            $route = Route::getRoutes()->match(Request::create($url));
            request()->setRouteResolver(fn () => $route);
            $this->assertSame([$expected], $this->navigationItems()
                ->filter(fn (NavigationItem $item): bool => $item->isActive())
                ->map(fn (NavigationItem $item): string => $item->getLabel())->values()->all(), $route->getName());
        }
    }

    private function navigationItems(): \Illuminate\Support\Collection
    {
        return collect(Filament::getPanel('app')->getNavigation())
            ->flatMap(fn (NavigationGroup $group): array => $group->getItems())
            ->values();
    }
}
