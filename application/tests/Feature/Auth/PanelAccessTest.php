<?php

namespace Tests\Feature\Auth;

use App\Filament\App\Auth\Login;
use App\Filament\App\Auth\Register;
use App\Filament\App\Pages\Dashboard;
use App\Filament\Resources\Core\UserResource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class PanelAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'session.driver' => 'array',
        ]);
        DB::purge('sqlite');
        Mail::fake();
        Event::fake([Registered::class]);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        // Livewire's test client skips StartSession on component requests.
        Livewire::listen('request', static function (): void {
            request()->setLaravelSession(session()->driver());
        });

        foreach ([
            '2014_10_12_000000_create_users_table',
            '2023_08_25_141329_add_active_user',
            '2023_08_23_115216_create_notifications_table',
            '2026_01_01_180346_create_authentication_log_table',
            '2026_06_09_160732_create_workflows_table',
            '2026_09_28_100000_add_onboarding_preferences_to_users_table',
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }

        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('widget');
            $table->string('subdomain')->nullable();
            $table->boolean('active')->default(false);
        });
        Schema::create('apps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('name');
            $table->integer('status');
            $table->date('expires_tariff_at')->nullable();
            $table->timestamp('installed_at')->nullable();
        });
    }

    public function test_registration_opens_integrations_even_before_the_cleanup_migration(): void
    {
        Livewire::test(Register::class)
            ->fillForm([
                'name' => 'New user',
                'email' => 'new@example.test',
                'password' => 'strong-password',
                'passwordConfirmation' => 'strong-password',
            ])
            ->call('register')
            ->assertHasNoErrors()
            ->assertRedirect(Dashboard::getUrl());

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->onboarding_completed_at);
        $this->actingAs($user)->get(Dashboard::getUrl())->assertOk()->assertSee('Подключить');
        $this->get(UserResource::getUrl('view', ['record' => $user]))
            ->assertOk()->assertSee('Изменить данные')->assertDontSee('Настройка платформы');
        $this->get('/panel/start')->assertNotFound();
    }

    public function test_login_ignores_a_stale_setup_url_and_keeps_crm_and_language_after_cleanup(): void
    {
        $user = User::withoutEvents(fn () => User::create([
            'name' => 'Existing user',
            'email' => 'existing@example.test',
            'password' => Hash::make('strong-password'),
            'crm_provider' => 'kommo',
            'locale' => 'en',
        ]));
        $migration = require database_path('migrations/2026_12_28_130000_remove_onboarding_fields_from_users.php');
        $migration->up();
        $this->assertFalse(Schema::hasColumn('users', 'industry'));
        $this->assertFalse(Schema::hasColumn('users', 'onboarding_completed_at'));

        $this->withSession(['url.intended' => url('/panel/start')]);
        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'strong-password'])
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(Dashboard::getUrl());

        $this->assertAuthenticatedAs($user);
        $this->get(Dashboard::getUrl())->assertOk()->assertDontSee('/panel/start', false);
        $this->assertSame('kommo', auth()->user()->crm_provider);
        $this->assertSame('en', app()->getLocale());
    }
}
