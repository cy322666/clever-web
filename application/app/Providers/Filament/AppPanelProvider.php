<?php

namespace App\Providers\Filament;

use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\WorkflowAdmin;
//use App\Filament\Resources\Billing\InvoiceRequestResource;
use App\Filament\Resources\Core\UserResource;
use App\Filament\WorkflowBuilder\CleverWorkflowsPlugin;
use App\Http\Controllers\System\IntegrationOpenController;
use App\Http\Controllers\WorkflowEditorAssetsController;
use App\Http\Middleware\ApplyUserLocale;
use Exception;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AppPanelProvider extends PanelProvider
{
    /**
     * @throws Exception
     */
    public function panel(Panel $panel): Panel
    {
        $plugins = [];

        if (
            class_exists(\Leek\FilamentWorkflows\WorkflowsPlugin::class)
            && class_exists(CleverWorkflowsPlugin::class)
        ) {
            $plugins[] = CleverWorkflowsPlugin::make();
            $panel->authenticatedRoutes(fn () => Route::get('workflows/editor-assets/{scope}', WorkflowEditorAssetsController::class)
                ->where('scope', '[a-f0-9]{64}')->name('workflows.editor-assets'));
        }

        return $panel
            ->id('app')
            ->default()
            ->path('panel')
            // Mark Filament runtime scripts as navigate-once. Only links explicitly
            // opted into navigation inside the workflow section may swap pages.
            ->spa(fn (): bool => request()->routeIs('filament.app.resources.workflows.index', 'filament.app.resources.workflows.create', 'filament.app.resources.workflows.edit'))
            ->spaUrlExceptions(['*'])
            ->homeUrl(fn (): string => Dashboard::getUrl())
            ->login(\App\Filament\App\Auth\Login::class)
            ->registration(\App\Filament\App\Auth\Register::class)
            ->passwordReset(resetAction: \App\Filament\App\Auth\ResetPassword::class)
            ->routes(fn () => Route::get('widgets/{widget}/start', [IntegrationOpenController::class, 'fromWidget'])
                ->where('widget', '[a-z0-9][a-z0-9-]*')->name('widgets.start'))
            ->brandName(fn (): string => request()->routeIs('filament.app.resources.workflows.*') ? '' : 'Clever')
            ->brandLogo(asset('logo/full_logo.png'))
            ->brandLogoHeight('2rem')
            ->renderHook(\Filament\View\PanelsRenderHook::HEAD_START, fn () => view('components.favicon'))
            ->renderHook(
                \Filament\View\PanelsRenderHook::SIMPLE_LAYOUT_START,
                fn () => view('filament.app.auth.theme-switcher'),
                scopes: [\App\Filament\App\Auth\Login::class, \App\Filament\App\Auth\Register::class],
            )
            ->font(
                'Mulish',
                asset('fonts/clevercrm/clevercrm-brandbook-v2.css'),
                LocalFontProvider::class,
            )
//            ->emailVerification()
//            ->profile(UserResource\Pages\EditUser::class)//TODO
            ->colors([
                'primary' => Color::hex('#ff4e36'),
                'gray' => Color::Neutral,
            ])
            ->plugins($plugins)
            ->pages([
                Dashboard::class,
            ])
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\\Filament\\App\\Pages')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverWidgets(in: app_path('Filament/App/Widgets'), for: 'App\\Filament\\App\\Widgets')
            ->databaseNotifications()
            ->renderHook(\Filament\View\PanelsRenderHook::USER_MENU_BEFORE, fn () => request()->routeIs('filament.app.resources.workflows.index', 'filament.app.resources.workflows.analytics')
                    ? view('filament.workflow-builder.workflow-theme-toggle')
                    : '')
            ->navigation(function (NavigationBuilder $builder): NavigationBuilder {

                return $builder->groups([

                    NavigationGroup::make('')
                        ->items([
                            NavigationItem::make('Profile')
                                ->label('Профиль')
                                ->icon('heroicon-o-user-circle')
                                ->url(fn (): string => UserResource::getUrl('view', ['record' => Auth::id()]))
                                ->activeWhen(fn (): bool => request()->routeIs(UserResource::getNavigationItemActiveRoutePattern())
                                    && (string) request()->route('record') === (string) Auth::id()),

                            NavigationItem::make('Market')
                                ->label('Интеграции')
                                ->icon('heroicon-o-squares-2x2')
                                ->activeWhen(fn (): bool => request()->routeIs(
                                    'filament.app.resources.workflows.*',
                                    'filament.app.resources.workflow-*',
                                    'filament.app.pages.workflow-help',
                                ))
                                ->url(fn (): string => Dashboard::getUrl()),

//архив
//                            NavigationItem::make('InvoiceRequests')
//                                ->label('Заявки на счет')
//                                ->icon('heroicon-o-document-text')
//                                ->visible(fn (): bool => (bool) auth()->user()?->is_root)
//                                ->url(fn (): string => InvoiceRequestResource::getUrl()),

                            NavigationItem::make('WorkflowAdmin')
                                ->label('Админ потоков')
                                ->icon('heroicon-o-shield-check')
                                ->activeWhen(fn (): bool => request()->routeIs(WorkflowAdmin::getRouteName()))
                                ->visible(fn (): bool => (bool) auth()->user()?->is_root)
                                ->url(fn (): string => WorkflowAdmin::getUrl()),
                        ]),
                ]);
            })
            ->globalSearch(false)
            ->breadcrumbs(false)
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ApplyUserLocale::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->sidebarWidth('13rem')
            ->collapsedSidebarWidth('3.5rem')
            ->sidebarCollapsibleOnDesktop();
    }
}
