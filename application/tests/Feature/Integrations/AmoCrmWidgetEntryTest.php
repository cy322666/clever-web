<?php

namespace Tests\Feature\Integrations;

use App\Filament\App\Auth\ResetPassword;
use App\Models\App;
use App\Models\User;
use App\Services\Integrations\AmoCrmInstallationStatus;
use App\Services\Integrations\AmoCrmWidgetEntry;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Support\FinderDatabase;
use Tests\TestCase;

class AmoCrmWidgetEntryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FinderDatabase::prepare();
        config([
            'widget_lifecycle.install_status_store' => 'array',
            'services.amocrm.client_id' => 'platform-fallback',
            'services.amocrm.widgets.finder.client_id' => 'finder-client',
            'services.amocrm.widgets.import-excel.client_id' => 'excel-client',
            'services.amocrm.widgets.workflows.client_id' => 'workflows-client',
            'services.amocrm.widgets.contact-merge.client_id' => 'merge-client',
            'services.amocrm.widgets.vetmanager.client_id' => ' ',
            'services.amocrm.widgets.tilda.client_id' => 'tilda-client',
            'queue.default' => 'sync',
        ]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    private function completedInstallation(bool $new, string $widget = 'finder'): string
    {
        $statuses = app(AmoCrmInstallationStatus::class);
        $token = $statuses->start($widget);
        $statuses->put($token, ['status' => 'completed', 'widget' => $widget, 'user_id' => 1, 'created_user' => $new]);

        return route('amocrm.installation.status', ['token' => $token]);
    }

    public function test_new_and_returning_excel_installers_use_the_shared_login(): void
    {
        $this->prepareLogin();
        $user = User::findOrFail(1);
        $user->forceFill(['password' => Hash::make('Widget-Test-Example26')])->save();
        $excel = App::create([
            'user_id' => 1, 'name' => 'import-excel', 'status' => App::STATE_ACTIVE,
            'resource_name' => config('integrations.definitions.import-excel.resource'),
        ]);
        $login = route('filament.app.auth.login');
        $entry = AmoCrmWidgetEntry::url('import-excel');
        foreach ([false, true] as $new) {
            $this->app['session']->flush();
            $this->get($this->completedInstallation($new, 'import-excel'))
                ->assertRedirect($login)->assertSessionHas('url.intended', $entry);
            $this->assertSharedLogin($login);
            $this->assertGuest();
        }
        $this->signInThroughSharedLogin($user, $entry);
        $this->get($entry)
            ->assertRedirect(route('integrations.open', ['app' => $excel->id]));
        $this->assertNull(AmoCrmWidgetEntry::expectedOwner('import-excel'));
    }

    public function test_widget_buttons_and_legacy_login_links_use_the_same_form(): void
    {
        $login = route('filament.app.auth.login');
        $this->assertSharedLogin($login);
        foreach (['import-excel', 'finder', 'workflows', 'contact-merge', 'tilda'] as $widget) {
            $entry = AmoCrmWidgetEntry::url($widget);
            $this->get($entry)->assertRedirect($login)->assertSessionHas('url.intended', $entry);
            $this->assertSharedLogin($login);
            $this->app['session']->flush();
            $this->assertSharedLogin($login.'?widget='.$widget);
            $this->assertSame($entry, session('url.intended'));
        }
        $this->app['session']->flush();
        foreach (['vetmanager', 'unknown', 'finder.test'] as $unsupported) {
            $this->get(AmoCrmWidgetEntry::url($unsupported))->assertNotFound();
            $this->assertSharedLogin($login.'?widget='.$unsupported);
        }
        $this->assertSharedLogin($login.'?widget[]=finder');
        $this->assertNull(session('url.intended'));
        $this->assertGuest();
    }

    private function assertSharedLogin(string $url): void
    {
        $this->get($url)->assertOk()
            ->assertSeeText(__('filament-panels::auth/pages/login.heading'))
            ->assertSee('href="'.route('filament.app.auth.register').'"', false)
            ->assertSee(Filament::getRequestPasswordResetUrl())
            ->assertDontSeeText('Вход в «')->assertDontSeeText('Первый вход')
            ->assertDontSeeText('Получить пароль');
    }

    public function test_legacy_widget_button_routes_by_widget_and_does_not_create_a_user(): void
    {
        $this->get('/api/amocrm/widget?widget=finder&amp;email=unused%40example.test')
            ->assertRedirect(AmoCrmWidgetEntry::url('finder'));
        $this->get('/api/amocrm/widget?widget=workflows')->assertRedirect(AmoCrmWidgetEntry::url('workflows'));
        $this->assertDatabaseCount('users', 2);
        $this->assertGuest();
    }

    public function test_returning_installer_and_wrong_account_are_distinguished(): void
    {
        $status = $this->completedInstallation(false);
        $this->get($status)->assertRedirect(route('filament.app.auth.login'))
            ->assertSessionHas('url.intended', AmoCrmWidgetEntry::url('finder'));
        $second = User::findOrFail(2);
        $this->actingAs($second)->get($status)->assertStatus(409);
        $this->get(AmoCrmWidgetEntry::url('finder'))->assertForbidden();
        $this->get(AmoCrmWidgetEntry::url('workflows'))->assertRedirect(route('filament.app.pages.dashboard'));
        $this->assertAuthenticatedAs($second);
        $this->actingAs(User::findOrFail(1))->get(AmoCrmWidgetEntry::url('finder'))
            ->assertRedirect(route('integrations.open', ['app' => 1]));
        $this->get($status)->assertRedirect(route('integrations.open', ['app' => 1]));
    }

    private function prepareLogin(): void
    {
        (require database_path('migrations/2026_01_01_180346_create_authentication_log_table.php'))->up();
        Schema::table('users', function (Blueprint $table) {
            $table->rememberToken();
            $table->string('locale')->nullable();
            $table->string('crm_provider')->nullable();
        });
    }

    public function test_signed_password_setup_returns_to_the_right_widget_via_shared_login(): void
    {
        $this->prepareLogin();
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        $user = User::findOrFail(1);
        config(['mail.default' => 'array']);
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $status = AmoCrmWidgetEntry::withPasswordLink('workflows', fn () => Password::sendResetLink(['email' => $user->email]));
        $this->assertSame(Password::RESET_LINK_SENT, $status);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $this->assertGuest();
        $message = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame($user->email, $message->getTo()[0]->getAddress());
        $this->assertSame(1, preg_match('~href="([^"]*password-reset[^"]+)"~', $message->getHtmlBody(), $match));
        $resetUrl = html_entity_decode($match[1]);
        parse_str(parse_url($resetUrl, PHP_URL_QUERY), $params);
        $this->assertSame('workflows', $params['widget']);
        $this->get($resetUrl)->assertOk();
        $this->get(str_replace('widget=workflows', 'widget=finder', $resetUrl))->assertForbidden();
        $this->app['session']->flush();
        Livewire::withQueryParams($params)->test(ResetPassword::class)
            ->set('password', 'Widget-Test-Example26')->set('passwordConfirmation', 'Widget-Test-Example26')
            ->call('resetPassword')->assertHasNoFormErrors()->assertRedirect(route('filament.app.auth.login'));
        $this->assertTrue(Hash::check('Widget-Test-Example26', $user->fresh()->password));
        $this->assertGuest();
        $this->signInThroughSharedLogin($user, AmoCrmWidgetEntry::url('workflows'));
        $this->get(AmoCrmWidgetEntry::url('workflows'))
            ->assertRedirect(route('integrations.open', ['app' => 2]));
    }

    private function signInThroughSharedLogin(User $user, string $expectedUrl): void
    {
        $form = $this->get(route('filament.app.auth.login'))->assertOk();
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $form->getContent(), $snapshot));
        $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => html_entity_decode($snapshot[1], ENT_QUOTES),
            'updates' => ['data.email' => $user->email, 'data.password' => 'Widget-Test-Example26'],
            'calls' => [['path' => '', 'method' => 'authenticate', 'params' => []]],
        ]]], ['X-Livewire' => 'true'])->assertOk()->assertJsonPath('components.0.effects.redirect', $expectedUrl);
        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('url.intended'));
    }
}
