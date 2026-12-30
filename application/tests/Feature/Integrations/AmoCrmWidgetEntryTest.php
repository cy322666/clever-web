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

    private function completedInstallation(bool $new, string $widget = 'finder', bool $sent = true): string
    {
        $statuses = app(AmoCrmInstallationStatus::class);
        $token = $statuses->start($widget);
        $statuses->put($token, [
            'status' => 'completed', 'widget' => $widget, 'user_id' => 1, 'created_user' => $new,
            'welcome_version' => $new ? AmoCrmWidgetEntry::welcomeVersion(User::findOrFail(1)) : null,
            'welcome_sent' => $sent,
        ]);

        return route('amocrm.installation.status', ['token' => $token]);
    }

    public function test_only_new_excel_installers_get_instructions_before_the_shared_login(): void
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
            $response = $this->get($this->completedInstallation($new, 'import-excel'))
                ->assertSessionHas('url.intended', $entry);
            if ($new) {
                $response->assertOk()->assertSee('Проверьте почту')->assertSee('Импорт Excel')
                    ->assertSee('f***@example.test')->assertDontSee($user->email)
                    ->assertSee('Отправить письмо ещё раз')->assertSee($login)
                    ->assertDontSee('type="password"', false)->assertDontSee('http-equiv="refresh"', false)
                    ->assertHeader('Referrer-Policy', 'no-referrer');
            } else {
                $response->assertRedirect($login);
            }
            $this->assertSharedLogin($login);
            $this->assertGuest();
        }
        $this->signInThroughSharedLogin($user, $entry);
        $this->get($entry)
            ->assertRedirect(route('integrations.open', ['app' => $excel->id]));
        $this->assertNull(AmoCrmWidgetEntry::expectedOwner('import-excel'));
    }

    public function test_resending_uses_only_the_new_owner_and_stops_after_setup(): void
    {
        $this->preparePasswordTokens();
        $user = User::findOrFail(1);
        $status = $this->completedInstallation(true, 'finder', false);
        $resend = route('amocrm.installation.resend', ['token' => basename($status)]);
        $mail = Mail::mailer('array')->getSymfonyTransport();
        $this->post($resend)->assertForbidden();
        $this->get($status.'?email=other@example.test')->assertOk()->assertSee('Не удалось отправить письмо')
            ->assertSee('f***@example.test')->assertDontSee('other@example.test');
        $this->get($status)->assertOk();
        $this->assertCount(0, $mail->messages());
        $this->post($resend, ['email' => 'other@example.test', 'widget' => 'workflows'])->assertRedirect($status);
        $this->get($status)->assertSee('Письмо отправлено повторно');
        $this->get($status)->assertSee('Проверьте почту')->assertDontSee('Не удалось отправить письмо');
        $message = $mail->messages()->sole()->getOriginalMessage();
        $this->assertSame($user->email, $message->getTo()[0]->getAddress());
        $this->assertSame('Ваш аккаунт Clever создан', $message->getSubject());
        $this->assertStringContainsString('widget=finder', $message->getHtmlBody());
        $this->post($resend)->assertRedirect($status);
        $this->get($status)->assertSee('Проверьте почту')->assertSee('через минуту');
        $this->assertCount(1, $mail->messages());
        $user->forceFill(['password' => Hash::make('new-password')])->save();
        $this->travel(2)->minutes();
        $this->post($resend)->assertForbidden();
        $this->get($status)->assertRedirect(route('filament.app.auth.login'));
        $this->assertCount(1, $mail->messages());
        $this->assertGuest();
    }

    public function test_a_widget_url_or_an_expired_installation_cannot_trigger_welcome_mail(): void
    {
        $this->prepareLogin();
        Mail::fake();
        $returning = $this->completedInstallation(false);
        $this->get($returning.'?created_user=1')->assertRedirect(route('filament.app.auth.login'));
        $this->post(route('amocrm.installation.resend', ['token' => basename($returning)]))->assertForbidden();
        $new = $this->completedInstallation(true);
        $this->get($new)->assertOk();
        $this->actingAs(User::findOrFail(2))->get($new)->assertStatus(409)->assertDontSee('f***@example.test');
        $this->post(route('amocrm.installation.resend', ['token' => basename($new)]))->assertForbidden();
        auth()->logout();
        $this->travel(31)->minutes();
        $this->get($new)->assertSee('Ссылка проверки устарела');
        $this->post(route('amocrm.installation.resend', ['token' => basename($new)]))->assertForbidden();
        Mail::assertNothingSent();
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

    private function preparePasswordTokens(): void
    {
        config(['mail.default' => 'array']);
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function test_signed_password_setup_returns_to_the_right_widget_via_shared_login(): void
    {
        $this->prepareLogin();
        $this->preparePasswordTokens();
        $user = User::findOrFail(1);
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $status = AmoCrmWidgetEntry::withPasswordLink('workflows', fn () => Password::sendResetLink(['email' => $user->email]));
        $this->assertSame(Password::RESET_LINK_SENT, $status);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $this->assertGuest();
        $message = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame($user->email, $message->getTo()[0]->getAddress());
        $this->assertSame('Ваш аккаунт Clever создан', $message->getSubject());
        $this->assertStringContainsString('Задать пароль', $message->getHtmlBody());
        $this->assertStringContainsString('Потоки', $message->getHtmlBody());
        $this->assertStringNotContainsString('сброс', mb_strtolower($message->getHtmlBody()));
        $this->assertSame(1, preg_match('~href="([^"]*password-reset[^"]+)"~', $message->getHtmlBody(), $match));
        $resetUrl = html_entity_decode($match[1]);
        parse_str(parse_url($resetUrl, PHP_URL_QUERY), $params);
        $this->assertSame('workflows', $params['widget']);
        $this->get($resetUrl)->assertOk()->assertSee('Задайте пароль')->assertSee('Задать пароль')->assertDontSee('Сбросить пароль');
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

    public function test_ordinary_password_recovery_remains_separate_from_first_access(): void
    {
        $this->preparePasswordTokens();
        $this->get(route('filament.app.auth.login', ['widget' => 'finder']))->assertOk();
        Password::sendResetLink(['email' => User::findOrFail(1)->email]);
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertStringContainsString('Сброс пароля', $message->getSubject());
        $this->assertStringNotContainsString('widget=', $message->getHtmlBody());
        $this->assertStringNotContainsString('Ваш аккаунт Clever создан', $message->getHtmlBody());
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
