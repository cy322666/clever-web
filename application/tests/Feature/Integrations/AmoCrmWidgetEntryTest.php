<?php

namespace Tests\Feature\Integrations;

use App\Filament\App\Auth\ResetPassword;
use App\Filament\App\Auth\WidgetFirstAccess;
use App\Filament\App\Pages\Onboarding;
use App\Models\User;
use App\Services\Integrations\AmoCrmInstallationStatus;
use App\Services\Integrations\AmoCrmWidgetEntry;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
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

    public function test_only_widget_entries_change_the_guest_experience(): void
    {
        $login = route('filament.app.auth.login');
        $register = route('filament.app.auth.register');
        $this->get($this->completedInstallation(true))->assertRedirect(AmoCrmWidgetEntry::url('finder'));
        foreach (['finder' => 'Контроль ответов', 'workflows' => 'Потоки', 'contact-merge' => 'Автосклейка дублей контактов'] as $widget => $label) {
            $page = $this->get(AmoCrmWidgetEntry::url($widget))->assertOk()->assertSee($label)->assertSee('Сброс пароля')
                ->assertDontSee($register);
            $dom = new \DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($dom);
            $this->assertCount(1, $xpath->query('//button[@type="submit" and normalize-space(.)="Получить пароль"]'));
            $links = $xpath->query('//a[normalize-space(.)="У меня уже есть пароль"]');
            $this->assertCount(1, $links);
            $href = $links->item(0)->getAttribute('href');
            $this->assertSame(AmoCrmWidgetEntry::loginUrl($widget), $href);
            $this->get($href)->assertOk()->assertSee('Вход в «'.$label.'»')
                ->assertSee('Первый вход? Задать пароль')->assertDontSee($register);
        }
        $this->get($login)->assertOk()->assertSee($register)->assertDontSee('Первый вход?');
        foreach (['vetmanager', 'unknown', 'finder.test'] as $unsupported) {
            $this->get(AmoCrmWidgetEntry::url($unsupported))->assertNotFound();
            $this->get(AmoCrmWidgetEntry::loginUrl($unsupported))->assertOk()->assertSee($register);
        }
        $this->get(AmoCrmWidgetEntry::url('tilda'))->assertRedirect(AmoCrmWidgetEntry::loginUrl('tilda'));
        $this->get(AmoCrmWidgetEntry::loginUrl('tilda'))->assertOk()->assertSee(route('filament.app.auth.register', ['widget' => 'tilda']));
        $this->get($login.'?widget[]=finder')->assertOk()->assertSee($register);
        $this->assertGuest();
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
        $this->get($status)->assertRedirect(AmoCrmWidgetEntry::loginUrl('finder'));
        $second = User::findOrFail(2);
        $this->actingAs($second)->get($status)->assertStatus(409);
        $this->get(AmoCrmWidgetEntry::url('finder'))->assertForbidden();
        $this->get(AmoCrmWidgetEntry::url('workflows'))->assertRedirect(route('filament.app.pages.dashboard'));
        $this->assertAuthenticatedAs($second);
        $this->actingAs(User::findOrFail(1))->get(AmoCrmWidgetEntry::url('finder'))
            ->assertRedirect(route('integrations.open', ['app' => 1]));
    }

    public function test_resend_and_signed_reset_return_to_the_right_widget_after_login_and_onboarding(): void
    {
        (require database_path('migrations/2026_01_01_180346_create_authentication_log_table.php'))->up();
        Schema::table('users', function (Blueprint $table) {
            $table->rememberToken();
            $table->string('locale')->nullable();
            $table->string('crm_provider')->nullable();
            $table->string('industry')->nullable();
            $table->timestamp('onboarding_completed_at')->nullable();
        });
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        $user = User::findOrFail(1);
        config(['mail.default' => 'array']);
        $transport = Mail::mailer('array')->getSymfonyTransport();
        Livewire::test(WidgetFirstAccess::class, ['widget' => 'workflows'])->set('data.email', $user->email)
            ->call('request')->assertHasNoFormErrors();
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
            ->call('resetPassword')->assertHasNoFormErrors()->assertRedirect(AmoCrmWidgetEntry::loginUrl('workflows'));
        $this->assertTrue(Hash::check('Widget-Test-Example26', $user->fresh()->password));
        $this->assertGuest();
        $form = $this->get(AmoCrmWidgetEntry::loginUrl('workflows'))->assertOk();
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $form->getContent(), $snapshot));
        $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => html_entity_decode($snapshot[1], ENT_QUOTES),
            'updates' => ['data.email' => $user->email, 'data.password' => 'Widget-Test-Example26'],
            'calls' => [['path' => '', 'method' => 'authenticate', 'params' => []]],
        ]]], ['X-Livewire' => 'true'])->assertOk()->assertJsonPath('components.0.effects.redirect', AmoCrmWidgetEntry::url('workflows'));
        $this->assertAuthenticatedAs($user);
        $this->get(AmoCrmWidgetEntry::url('workflows'))->assertRedirect(Onboarding::getUrl());
        Livewire::test(Onboarding::class)->set('industry', 'services')->call('complete')
            ->assertHasNoErrors()->assertRedirect(route('integrations.open', ['app' => 2]));
    }
}
