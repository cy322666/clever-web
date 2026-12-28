<?php

namespace Tests\Feature\ContactMerge;

use App\Console\Commands\Billing\SyncSubscriptionPlans;
use App\Filament\Resources\Integrations\ContactMerge\Pages\ContactMergeHistory;
use App\Filament\Resources\Integrations\ContactMerge\Pages\ManageContactMerge;
use App\Filament\Resources\Integrations\ContactMerge\Widgets\ContactMergeHistoryStats;
use App\Filament\Resources\Integrations\ContactMergeResource;
use App\Http\Middleware\VerifyCsrfToken;
use App\Jobs\ContactMerge\ConnectWebhooks;
use App\Jobs\ContactMerge\ProcessOperation;
use App\Jobs\ContactMerge\ScanContacts;
use App\Models\App;
use App\Models\Billing\WidgetSubscription;
use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Models\User;
use App\Services\amoCRM\Client;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\Discovery;
use App\Services\ContactMerge\HistoryContacts;
use App\Services\ContactMerge\TrialLimit;
use Filament\Facades\Filament;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mockery;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

class PanelTest extends TestCase
{
    private const URL = '/contact-merge/panel-api/';

    private Setting $own;

    private Setting $other;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => str_repeat('v', 32), 'cache.default' => 'array', 'session.driver' => 'array',
            'database.default' => 'contact_panel', 'database.connections.contact_panel' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
            ]]);
        DB::purge('contact_panel');
        $apiLimit = $this->app->make(RateLimiter::class)->limiter('api');
        $this->app->forgetInstance(RateLimiter::class);
        $this->app->make(RateLimiter::class)->for('api', $apiLimit);
        Queue::fake();
        Http::preventStrayRequests();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->boolean('active')->default(true);
            $table->string('crm_provider')->default('amocrm');
        });
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('amo_account_id')->nullable();
            $table->string('widget')->nullable();
            $table->string('subdomain');
            $table->string('zone')->default('ru');
            $table->boolean('active')->default(true);
            $table->string('refresh_token')->nullable();
            foreach (['access_token', 'client_id', 'client_secret', 'code', 'redirect_uri'] as $key) {
                $table->string($key)->nullable();
            }
            $table->unsignedInteger('expires_in')->nullable();
            $table->unsignedInteger('created_at')->nullable();
        });
        Schema::create('apps', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id');
            $table->integer('setting_id')->nullable();
            $table->string('name');
            $table->string('resource_name');
            $table->integer('status');
            $table->date('expires_tariff_at')->nullable();
            $table->timestamp('installed_at')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_17_120000_create_contact_merge_tables.php'))->up();
        (require database_path('migrations/2026_12_17_120100_create_contact_merge_discovery_tables.php'))->up();
        (require database_path('migrations/2026_12_18_120000_add_merge_limit_to_contact_merge_scans.php'))->up();
        (require database_path('migrations/2026_12_18_080000_add_archived_at_to_contact_merge_operations.php'))->up();
        $this->own = $this->tenant(1);
        $this->other = $this->tenant(2);

        $api = Mockery::mock(AmoContactMergeService::class);
        $api->allows('fields')->andReturn([['id' => 9, 'name' => 'Город']]);
        $api->allows('tags')->andReturn([['id' => 5, 'name' => 'Клиент']]);
        $this->app->bind(AmoContactMergeService::class, fn () => $api);
    }

    private function tenant(int $id): Setting
    {
        DB::table('users')->insert(['id' => $id]);
        DB::table('accounts')->insert(['id' => $id, 'user_id' => $id, 'widget' => 'default', 'amo_account_id' => 100 + $id,
            'subdomain' => 'panel-'.$id, 'refresh_token' => 'fixture']);
        $setting = Setting::create(['user_id' => $id, 'account_id' => $id, 'enabled' => true, 'active' => true]);
        DB::table('apps')->insert(['user_id' => $id, 'name' => 'contact-merge', 'resource_name' => ContactMergeResource::class,
            'setting_id' => $setting->id, 'status' => App::STATE_ACTIVE, 'expires_tariff_at' => now()->addDay()]);

        return $setting;
    }

    private function operation(Setting $setting, int $primary): Operation
    {
        return Operation::create(['setting_id' => $setting->id, 'account_id' => $setting->account_id,
            'amo_account_id' => $setting->account->amo_account_id, 'primary_id' => $primary, 'secondary_id' => $primary + 1,
            'status' => 'merged', 'source' => 'scan', 'reasons' => ['phone'], 'unmerge_hash' => 'fixture-hash']);
    }

    public function test_filament_settings_page_mounts_for_its_owner_and_protects_other_records(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Livewire::test(ManageContactMerge::class, ['record' => $this->own->id])
            ->assertSuccessful()->assertSee('clever-contact-merge-panel', false)->assertSee('contact-merge/panel-api', false)
            ->assertSee(ContactMergeResource::getUrl('history', ['record' => $this->own]), false)
            ->assertDontSee('data-cm-tabs', false)->assertDontSee('data-tab=', false)
            ->assertSeeInOrder(['Сохранить правила', '<aside class="cm-sidebar">', 'href="#contact-merge-scan"',
                'Оплатить виджет', 'id="contact-merge-scan"', 'Обработка базы', 'data-cm-refresh', 'Лимит склеек',
                'Последний запуск', 'Запустить анализ', 'Объединить дубли в базе', 'id="contact-merge-quantity"',
                'Всю базу', 'Указать количество', 'form="contact-merge-quantity"', '</aside>'], false);
        Livewire::test(ManageContactMerge::class, ['record' => $this->other->id])->assertNotFound();
    }

    public function test_pricing_modal_shows_only_the_two_published_contact_merge_plans(): void
    {
        (require database_path('migrations/2026_06_14_020000_create_manual_subscription_tables.php'))->up();
        (require database_path('migrations/2026_06_14_030000_add_widget_to_subscription_plans.php'))->up();
        $sync = new SyncSubscriptionPlans();
        $sync->setLaravel($this->app);
        $this->assertSame(0, (new CommandTester($sync))->execute(['--widget' => 'contact-merge']));
        $this->assertSame([6000, 10000], DB::table('subscription_plans')->where('widget', 'contact-merge')
            ->where('is_active', true)->orderBy('period_days')->pluck('price_rub')->all());

        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Livewire::test(ManageContactMerge::class, ['record' => $this->own->id])
            ->assertSuccessful()
            ->assertSeeInOrder(['Тарифы автосклейки', '6 месяцев', '6 000 руб.', '12 месяцев', '10 000 руб.', '100 склеек'])
            ->assertDontSee('Стоимость и условия продления можно уточнить');
    }

    public function test_native_form_preserves_saved_rules_when_a_field_or_tag_disappears_and_widget_is_paused(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $before = array_replace($this->own->options(), [
            'groups' => [['phone', 'cf:91'], ['email']],
            'exclude_tags' => [5, 'Бывший клиент'],
            'exclude_phones' => ['+7 999 123-45-67'],
            'exclude_fields' => ['cf:91' => ['Архив', 34], 'name' => ['Тест']],
            'field_priority' => ['cf:91' => 'secondary'],
            'primary' => 'with_leads', 'responsible' => 'oldest',
        ]);
        $this->own->update(['settings' => $before]);
        $page = Livewire::test(ManageContactMerge::class, ['record' => $this->own->id]);
        $page->assertSee('Сохранить правила')->assertSee('fi-fo-repeater', false)
            ->assertSee('fi-toggle', false)->assertSee('wire:submit="saveRules"', false)
            ->assertSet('data.primary', 'with_leads');
        $this->putJson(self::URL.'settings', ['active' => false])->assertOk();
        $page->set('data.delay_seconds', 75)->set('data.auto_enabled', true)
            ->set('data.user_id', 2)->set('data.enabled', true)->call('saveRules')
            ->assertHasNoFormErrors()->assertDispatched('contact-merge-rules-saved');
        $saved = $this->own->fresh();
        $this->assertFalse($saved->enabled);
        $this->assertSame(1, $saved->user_id);
        $this->assertSame(array_replace($before, ['delay_seconds' => 75, 'auto_enabled' => true]), $saved->options());
        $this->assertFalse($this->other->fresh()->options()['auto_enabled']);
        Queue::assertNothingPushed();
    }

    public function test_native_form_validates_bad_rules_and_rechecks_subscription_at_submit(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $original = $this->own->options();
        $page = Livewire::test(ManageContactMerge::class, ['record' => $this->own->id]);
        $page->set('data.delay_seconds', -1)->call('saveRules')->assertHasFormErrors(['delay_seconds' => 'min']);
        $page->set('data.delay_seconds', 60)->set('data.exclude_phones', ['bad'])->call('saveRules')
            ->assertHasErrors(['data.exclude_phones.0']);
        $page->set('data.exclude_phones', [])->set('data.groups', [])->call('saveRules')
            ->assertHasFormErrors(['groups']);
        $this->assertSame($original, $this->own->fresh()->options());
        DB::table('apps')->where('user_id', 1)->update(['expires_tariff_at' => now()->subDay()->toDateString()]);
        $page->call('save', false)->assertForbidden();
        $this->assertSame($original, $this->own->fresh()->options());
        Queue::assertNothingPushed();
    }

    public function test_guests_and_disabled_platform_users_cannot_access_panel_endpoints(): void
    {
        $this->getJson(self::URL.'settings')->assertUnauthorized();
        $this->postJson(self::URL.'connect-shared')->assertUnauthorized();
        DB::table('users')->where('id', 1)->update(['active' => false]);
        $this->actingAs(User::findOrFail(1));
        $this->getJson(self::URL.'history')->assertForbidden();
    }

    public function test_amocrm_has_no_management_endpoints_or_browser_widget_package(): void
    {
        foreach ([
            'settings' => 'GET', 'history' => 'GET', 'statistics' => 'GET',
            'scans' => 'POST', 'undo' => 'POST', 'connect-shared' => 'POST',
        ] as $path => $method) {
            $this->json($method, '/api/contact-merge/'.$path)->assertNotFound();
        }
        $this->putJson('/api/contact-merge/settings', [])->assertNotFound();
        foreach (['widget.zip', 'manifest.json', 'script.js'] as $file) {
            $this->assertFileDoesNotExist(public_path('amocrm/contact-merge/'.$file));
        }
    }

    public function test_authenticated_panel_writes_require_the_session_csrf_token(): void
    {
        // Enable the normal web middleware's token check during this HTTP test.
        $this->app->instance(VerifyCsrfToken::class, new class($this->app, $this->app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->actingAs(User::findOrFail(1));
        $options = $this->own->options();
        $payload = ['settings' => $options, 'active' => true];
        $this->withSession(['_token' => 'test-session-token']);
        $this->putJson(self::URL.'settings', $payload)->assertStatus(419);
        $this->postJson(self::URL.'scans', ['mode' => 'analyze'])->assertStatus(419);
        $this->postJson(self::URL.'undo', ['ids' => [1]])->assertStatus(419);
        $this->postJson(self::URL.'connect-shared')->assertStatus(419);
        Queue::assertNothingPushed();
        $this->putJson(self::URL.'settings', $payload, ['X-CSRF-TOKEN' => 'test-session-token'])->assertOk();
    }

    public function test_paused_widget_keeps_its_rule_editor_available_to_the_owner(): void
    {
        $this->own->update(['enabled' => false]);
        $this->actingAs(User::findOrFail(1))->getJson(self::URL.'settings')
            ->assertOk()->assertJsonPath('can_edit', true)->assertJsonPath('write_enabled', false)
            ->assertJsonPath('active', false)->assertJsonPath('tags.0.id', 5);
    }

    public function test_header_and_rule_form_can_save_independently(): void
    {
        $this->actingAs(User::findOrFail(1));
        $settings = array_replace($this->own->options(), ['delay_seconds' => 300]);
        $this->putJson(self::URL.'settings', ['active' => false])->assertOk()->assertJsonPath('active', false);
        $this->putJson(self::URL.'settings', ['settings' => $settings])->assertOk()->assertJsonPath('active', false);
        $this->putJson(self::URL.'settings', ['active' => true])->assertOk()->assertJsonPath('settings.delay_seconds', 300);
        $this->putJson(self::URL.'settings', ['active' => true, 'settings' => []])->assertUnprocessable();
        $this->putJson(self::URL.'settings', [])->assertUnprocessable();
        Queue::assertNothingPushed();
    }

    public function test_webhook_registration_waits_for_commit_and_repeated_saves_share_the_job(): void
    {
        $this->actingAs(User::findOrFail(1));
        $options = array_replace($this->own->options(), ['auto_enabled' => true]);
        DB::beginTransaction();
        try {
            $this->putJson(self::URL.'settings', ['settings' => $options])->assertOk();
            Queue::assertNotPushed(ConnectWebhooks::class);
        } finally {
            DB::rollBack();
        }
        $this->assertFalse($this->own->fresh()->options()['auto_enabled']);
        $this->putJson(self::URL.'settings', ['settings' => $options])->assertOk();
        $options['delay_seconds'] = 180;
        $this->putJson(self::URL.'settings', ['settings' => $options])->assertOk();
        $this->assertSame(180, $this->own->fresh()->options()['delay_seconds']);
        Queue::assertPushed(ConnectWebhooks::class, 1);
    }

    public function test_owner_reads_and_saves_rules_then_starts_an_analysis_via_panel_routes(): void
    {
        $this->actingAs(User::findOrFail(1));
        $this->getJson(self::URL.'settings?setting_id='.$this->other->id)->assertOk()
            ->assertJsonPath('account', 'panel-1')->assertJsonPath('fields.0.id', 9)->assertJsonPath('tags.0.name', 'Клиент')
            ->assertJsonPath('can_edit', true)->assertJsonPath('write_enabled', true);
        $options = array_replace($this->own->options(), [
            'auto_enabled' => true, 'groups' => [['phone', 'cf:9']], 'delay_seconds' => 180,
        ]);
        $this->putJson(self::URL.'settings', ['active' => true, 'settings' => $options,
            'setting_id' => $this->other->id, 'account_id' => 2])->assertOk()->assertJsonPath('settings.delay_seconds', 180);
        $this->assertSame([['phone', 'cf:9']], $this->own->fresh()->options()['groups']);
        $this->assertFalse($this->other->fresh()->options()['auto_enabled']);
        Queue::assertPushed(ConnectWebhooks::class, 1);
        Queue::assertPushed(ScanContacts::class, 1);
        $run = $this->postJson(self::URL.'scans', ['mode' => 'analyze'])->assertAccepted()->json('id');
        $this->getJson(self::URL.'statistics')->assertOk()->assertJsonPath('scan.id', $run)->assertJsonPath('scan.mode', 'analyze');
        $options['groups'] = [[]];
        $this->putJson(self::URL.'settings', ['active' => true, 'settings' => $options])
            ->assertUnprocessable()->assertJsonValidationErrors('settings');
    }

    public function test_merge_scan_validates_the_quantity_and_never_upgrades_an_active_request_to_a_wider_scope(): void
    {
        $this->actingAs(User::findOrFail(1));
        foreach ([null, '', 0, -1, 1.5, 'abc'] as $invalid) {
            $this->postJson(self::URL.'scans', ['mode' => 'merge', 'scope' => 'limited', 'limit' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('limit');
        }
        $this->postJson(self::URL.'scans', ['mode' => 'merge', 'scope' => 'limited'])->assertUnprocessable();
        $this->postJson(self::URL.'scans', ['mode' => 'merge', 'scope' => 'all', 'limit' => 4])->assertUnprocessable();
        $this->postJson(self::URL.'scans', ['mode' => 'analyze', 'limit' => 4])->assertUnprocessable();
        Queue::assertNothingPushed();

        $limited = ['mode' => 'merge', 'scope' => 'limited', 'limit' => '4'];
        $id = $this->postJson(self::URL.'scans', $limited)->assertAccepted()->json('id');
        $this->postJson(self::URL.'scans', $limited)->assertAccepted()->assertJsonPath('id', $id);
        $this->postJson(self::URL.'scans', ['mode' => 'merge', 'scope' => 'all'])->assertUnprocessable();
        $this->postJson(self::URL.'scans', ['mode' => 'merge', 'scope' => 'limited', 'limit' => 3])->assertUnprocessable();
        $this->getJson(self::URL.'statistics')->assertOk()->assertJsonPath('scan.mode', 'merge')->assertJsonPath('scan.merge_limit', 4)
            ->assertJsonPath('scan.selected_pairs', 0);
        Queue::assertPushed(ScanContacts::class, 1);

        DB::table('contact_merge_scans')->where('id', $id)->update(['status' => 'completed']);
        $all = $this->postJson(self::URL.'scans', ['mode' => 'merge', 'scope' => 'all'])->assertAccepted()->json('id');
        $this->postJson(self::URL.'scans', ['mode' => 'merge'])->assertAccepted()->assertJsonPath('id', $all);
        $this->getJson(self::URL.'statistics')->assertOk()->assertJsonPath('scan.merge_limit', null);
        $this->postJson(self::URL.'scans', $limited)->assertUnprocessable();
        Queue::assertPushed(ScanContacts::class, 2);
    }

    public function test_history_filters_period_and_contact_and_bulk_undo_only_touches_visible_tenant(): void
    {
        $this->actingAs(User::findOrFail(1));
        $one = $this->operation($this->own, 24);
        $two = $this->operation($this->own, 28);
        $other = $this->operation($this->other, 24);
        $this->operation($this->own, 25)->update(['created_at' => now()->subDays(5)]);
        $today = now()->toDateString();
        $history = $this->getJson(self::URL."history?contact_id=25&from={$today}&to={$today}")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $one->id)
            ->assertJsonPath('data.0.can_undo', true)->json('data.0');
        $this->assertArrayNotHasKey('unmerge_hash', $history);
        $this->assertArrayNotHasKey('before', $history);
        $this->getJson(self::URL.'statistics')->assertOk()->assertJsonPath('counts.merged', 3);
        $ids = [$one->id, $two->id, $other->id];
        $this->postJson(self::URL.'undo', ['ids' => $ids])->assertAccepted()->assertJsonPath('queued', 2);
        $this->postJson(self::URL.'undo', ['ids' => $ids])->assertAccepted()->assertJsonPath('queued', 0);
        $this->assertSame('merged', $other->fresh()->status);
        Queue::assertPushed(ProcessOperation::class, 2);
        Queue::assertNotPushed(ProcessOperation::class, fn ($job) => $job->operationId === $other->id);
    }

    public function test_open_history_observes_worker_status_and_undo_availability_on_its_next_tick(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $op = $this->operation($this->own, 121);
        $op->update(['status' => 'verifying']);
        $page = Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->assertSeeHtml('wire:poll.1s="refreshOperationStatuses"')
            ->assertSee('Проверяем склейку')->assertTableActionHidden('undo', $op);
        $page->call('refreshOperationStatuses')->assertNotDispatched('contact-merge-history-updated');
        $op->update(['status' => 'merged']);
        $page->call('refreshOperationStatuses')->assertSee('Объединено')
            ->assertDispatched('contact-merge-history-updated')->assertTableActionVisible('undo', $op);
        $page->callTableAction('undo', $op)->assertSee('Ожидает отмены');
        $op->update(['status' => 'undone']);
        $page->call('refreshOperationStatuses')->assertSee('Отменено')->assertTableActionHidden('undo', $op);
    }

    public function test_native_history_scopes_rows_filters_both_contact_ids_and_queues_eligible_undo(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $main = $this->operation($this->own, 121);
        $secondary = $this->operation($this->own, 120);
        $yesterday = $this->operation($this->own, 121);
        $yesterday->update(['created_at' => now()->subDay()->startOfDay()]);
        $noRollback = $this->operation($this->own, 801);
        $noRollback->update(['unmerge_hash' => null, 'status' => 'analyzed']);
        $other = $this->operation($this->other, 121);
        $stale = $this->operation($this->own, 701);
        $stale->update(['amo_account_id' => 987]);
        $page = Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->assertSuccessful()->assertSee(ContactMergeResource::getUrl('edit', ['record' => $this->own]), false)
            ->assertCanSeeTableRecords([$main, $secondary, $yesterday, $noRollback])->assertCountTableRecords(4)
            ->assertTableColumnFormattedStateSet('created_at', $main->created_at->format('d.m H:i'), $main)
            ->assertCanNotSeeTableRecords([$other, $stale])->assertDontSee('fixture-hash')
            ->assertTableActionHidden('undo', $noRollback);
        $date = $page->instance()->getTable()->getColumn('created_at');
        $this->assertSame($main->created_at->format('d.m.Y H:i'), $date->getTooltip($main->created_at));
        $page->filterTable('contact_id', ['value' => 121])
            ->filterTable('period', ['from' => today()->toDateString(), 'to' => today()->toDateString()])
            ->assertCanSeeTableRecords([$main, $secondary])->assertCountTableRecords(2);
        $page->callTableAction('undo', $main)->assertHasNoErrors();
        $this->assertSame('undo_queued', $main->fresh()->status);
        $page->callTableBulkAction('undoSelected', [$secondary, $other, $stale])->assertHasNoErrors();
        $this->assertSame('undo_queued', $secondary->fresh()->status);
        $this->assertSame('merged', $other->fresh()->status);
        $this->assertSame('merged', $stale->fresh()->status);
        $this->assertSame('merged', $yesterday->fresh()->status);
        Livewire::test(ContactMergeHistory::class, ['record' => $this->other->id])->assertNotFound();
        DB::table('apps')->where('user_id', 1)->update(['expires_tariff_at' => today()->subDay()->toDateString()]);
        Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->assertCanSeeTableRecords([$yesterday])->assertTableActionHidden('undo', $yesterday)
            ->assertTableBulkActionHidden('undoSelected');
    }

    public function test_history_filters_by_status_alongside_contact_id_and_period(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $merged = $this->operation($this->own, 120);
        $rows = [];
        foreach (['analyzed', 'queued', 'verifying', 'undo_queued', 'undo_verifying', 'undone', 'skipped', 'failed', 'review'] as $status) {
            $rows[$status] = $this->operation($this->own, 121);
            $rows[$status]->update(['status' => $status, 'unmerge_hash' => null]);
        }
        $this->operation($this->own, 121)->update(['created_at' => today()->subDay()]);
        $this->operation($this->own, 500);
        $other = $this->operation($this->other, 120);
        $other->update(['status' => 'review']);
        $today = today()->toDateString();

        $page = Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])->assertTableFilterVisible('status');
        $this->assertSame(['analyzed' => 'Найдены дубли', 'in_progress' => 'В работе', 'merged' => 'Объединено',
            'undone' => 'Отменено', 'attention' => 'Требуют внимания'], $page->instance()->getTable()->getFilter('status')->getOptions());

        $page->filterTable('contact_id', ['value' => 121])
            ->filterTable('period', ['from' => $today, 'to' => $today])
            ->filterTable('status', 'analyzed')
            ->assertCountTableRecords(1)->assertCanSeeTableRecords([$rows['analyzed']])
            ->filterTable('status', 'in_progress')
            ->assertCountTableRecords(4)->assertCanSeeTableRecords([$rows['queued'], $rows['verifying'], $rows['undo_queued'], $rows['undo_verifying']])
            ->filterTable('status', 'merged')
            ->assertCountTableRecords(1)->assertCanSeeTableRecords([$merged])
            ->filterTable('status', 'undone')
            ->assertCountTableRecords(1)->assertCanSeeTableRecords([$rows['undone']])
            ->filterTable('status', 'attention')
            ->assertCountTableRecords(2)->assertCanSeeTableRecords([$rows['failed'], $rows['review']])->assertCanNotSeeTableRecords([$other])
            ->filterTable('status', 'failed')
            ->assertCountTableRecords(1)->assertCanSeeTableRecords([$rows['failed']])->assertSee('Статус «Ошибка»')
            ->filterTable('status', null)->assertCountTableRecords(10)->assertCanSeeTableRecords([$rows['skipped']])
            ->resetTableFilters()->assertCountTableRecords(12)->assertCanNotSeeTableRecords([$other]);
        Queue::assertNothingPushed();
    }

    public function test_clear_history_requires_confirmation_and_archives_only_finished_rows_of_the_current_installation(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $finished = [];
        foreach (['merged', 'analyzed', 'failed', 'skipped', 'undone'] as $key => $status) {
            $row = $this->operation($this->own, 300 + $key * 2);
            $row->update(['status' => $status]);
            $finished[] = $row;
        }
        $merged = $finished[0];
        $merged->update(['before' => [300 => ['id' => 300, 'account_id' => 101]], 'dedup_key' => 'keep-me']);
        $raw = $merged->fresh()->getRawOriginal();
        $pending = [];
        foreach (['queued', 'verifying', 'undo_queued', 'undo_verifying', 'review'] as $key => $status) {
            $row = $this->operation($this->own, 400 + $key * 2);
            $row->update(['status' => $status]);
            $pending[] = $row;
        }
        $other = $this->operation($this->other, 300);
        $stale = $this->operation($this->own, 300);
        $stale->update(['amo_account_id' => 987]);
        $page = Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->assertActionEnabled('clearHistory')->mountAction('clearHistory')
            ->assertMountedActionModalSee(['Очистить историю?', 'со всех страниц (5)', 'Контакты в amoCRM не изменятся.'])
            ->unmountAction()->assertCountTableRecords(10);
        $this->assertSame(0, Operation::whereNotNull('archived_at')->count());
        $page->mountAction('clearHistory')->callMountedAction()->assertHasNoErrors()
            ->assertDispatchedTo(ContactMergeHistoryStats::class, 'contact-merge-history-cleared')
            ->assertCountTableRecords(5)->assertCanSeeTableRecords($pending)->assertCanNotSeeTableRecords($finished)
            ->assertActionDisabled('clearHistory');
        $this->assertSame(5, Operation::whereNotNull('archived_at')->count());
        $this->assertNull($other->fresh()->archived_at);
        $this->assertNull($stale->fresh()->archived_at);
        $this->assertEquals($raw, array_replace($merged->fresh()->getRawOriginal(), ['archived_at' => null]));
        $this->getJson(self::URL.'history')->assertOk()->assertJsonPath('total', 5);
        $this->getJson(self::URL.'statistics')->assertOk()->assertJsonMissingPath('counts.merged')
            ->assertJsonPath('counts.review', 1);
        $page->filterTable('archived')->assertActionHidden('clearHistory')
            ->assertCountTableRecords(5)->assertCanSeeTableRecords($finished)
            ->callTableAction('undo', $merged)->assertHasNoErrors()->assertCountTableRecords(4)
            ->resetTableFilters()->assertCanSeeTableRecords([$merged])->assertCountTableRecords(6);
        $this->assertSame('undo_queued', $merged->fresh()->status);
        $this->assertNull($merged->fresh()->archived_at);
        Queue::assertPushed(ProcessOperation::class, 1);
    }

    public function test_clear_history_applies_current_filters_beyond_the_first_page_and_leaves_new_rows_alone(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $pending = $this->operation($this->own, 500);
        $pending->update(['status' => 'verifying', 'due_at' => now()]);
        for ($i = 0; $i < 41; $i++) {
            $this->operation($this->own, 500);
        }
        $failed = $this->operation($this->own, 500);
        $failed->update(['status' => 'failed']);
        $old = $this->operation($this->own, 500);
        $old->update(['created_at' => today()->subDay()]);
        $different = $this->operation($this->own, 600);
        $page = Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->filterTable('contact_id', ['value' => 501])->filterTable('status', 'merged')
            ->filterTable('period', ['from' => today()->toDateString(), 'to' => today()->toDateString()])
            ->mountAction('clearHistory')->assertMountedActionModalSee('по текущим фильтрам со всех страниц (41)');
        $new = $this->operation($this->own, 500);
        $this->travel(2)->seconds();
        $pending->update(['status' => 'merged', 'due_at' => null]);
        $page->callMountedAction()->assertHasNoErrors()->assertCountTableRecords(2)->assertCanSeeTableRecords([$new, $pending])
            ->resetTableFilters()->assertCountTableRecords(5)->assertCanSeeTableRecords([$failed, $old, $different, $new, $pending]);
        $this->assertSame(41, Operation::historyRows($this->own, true)->count());
    }

    public function test_history_shows_status_and_result_in_separate_columns(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $merged = $this->operation($this->own, 701);
        $skipped = $this->operation($this->own, 711);
        $skipped->update(['status' => 'skipped', 'detail' => 'Карточки или правила изменились.', 'unmerge_hash' => null]);

        Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->assertSeeInOrder(['Причина', 'Статус', 'Результат'])
            ->assertTableColumnFormattedStateSet('status', 'Пропущено', $skipped)
            ->assertTableColumnDoesNotHaveDescription('status', $skipped->detail, $skipped)
            ->assertTableColumnStateSet('detail', $skipped->detail, $skipped)
            ->assertTableColumnFormattedStateSet('status', 'Объединено', $merged)
            ->assertTableColumnStateSet('detail', null, $merged);
    }

    public function test_history_contact_id_opens_both_contacts_in_one_read_only_comparison(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $op = $this->operation($this->own, 721);
        $name = '<b>Анна</b>';
        $op->update(['before' => [
            721 => ['id' => 721, 'account_id' => 101, 'name' => $name, 'custom_fields_values' => [
                ['field_id' => 10, 'field_code' => 'PHONE', 'field_name' => 'Телефон', 'field_type' => 'multitext',
                    'values' => [['value' => '+79990000001']]],
            ], '_embedded' => ['tags' => [['id' => 5, 'name' => 'Контрольный тег']], 'leads' => [['id' => 921501]]]],
            722 => ['id' => 722, 'account_id' => 101, 'name' => 'Анна Петрова', 'custom_fields_values' => [
                ['field_id' => 11, 'field_code' => 'EMAIL', 'field_name' => 'Email', 'field_type' => 'multitext',
                    'values' => [['value' => 'anna@example.test']]],
            ]],
            'expected' => ['name' => 'internal-expected-state'],
        ]]);
        $stored = $op->fresh()->getRawOriginal();
        $page = Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->assertSeeInOrder(['Дата', 'ID контакта', 'Источник'])
            ->assertTableColumnStateSet('primary_id', 721, $op)
            ->assertTableColumnDoesNotExist('secondary_id')
            ->assertDontSee(['Анна Петрова', '+79990000001', 'anna@example.test', 'internal-expected-state'], true, false);
        $action = $page->instance()->getTable()->getColumn('primary_id')->getAction();
        $this->assertSame('compareContacts', $action->getName());
        $page->mountTableAction($action->getName(), $op)->assertSuccessful()
            ->assertMountedActionModalDontSee('Сравнение контактов')
            ->assertMountedActionModalDontSeeHtml('fi-modal-header')
            ->assertMountedActionModalSee('Открыть')
            ->assertMountedActionModalSeeHtml('href="https://panel-1.amocrm.ru/contacts/detail/721" target="_blank"')
            ->assertMountedActionModalDontSeeHtml('/contacts/detail/722')
            ->assertMountedActionModalSee(['Основной контакт №721', 'Второй контакт №722', 'Закрыть', $name, 'Анна Петрова',
                '+79990000001', 'anna@example.test', 'Контрольный тег', '921501'])
            ->assertMountedActionModalDontSeeHtml($name)
            ->assertMountedActionModalDontSee(['internal-expected-state', 'fixture-hash', 'unmerge_hash', 'dedup_key'])
            ->unmountTableAction();
        $this->assertSame($stored, $op->fresh()->getRawOriginal());
        Queue::assertNothingPushed();
    }

    public function test_history_comparison_refuses_foreign_operations_and_mismatched_snapshot_owners(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $other = $this->operation($this->other, 731);
        $other->update(['before' => [731 => ['id' => 731, 'account_id' => 102, 'name' => 'foreign-operation-contact']]]);
        $own = $this->operation($this->own, 741);
        $own->update(['before' => [
            741 => ['id' => 741, 'account_id' => 102, 'name' => 'foreign-snapshot-contact'],
            742 => ['id' => 742, 'account_id' => 101, 'name' => 'Наш контакт'],
        ]]);
        Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->call('mountTableAction', 'compareContacts', (string) $other->id)->assertSet('mountedActions', [])
            ->assertDontSee('foreign-operation-contact', true, false)
            ->mountTableAction('compareContacts', $own)->assertMountedActionModalSee('Наш контакт')
            ->assertMountedActionModalDontSee('foreign-snapshot-contact');
        $this->assertSame('merged', $other->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_history_comparison_reads_missing_cards_on_open_and_displays_unavailable_contact(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $op = $this->operation($this->own, 761);
        $op->update(['status' => 'analyzed', 'unmerge_hash' => null]);
        $api = Mockery::mock(AmoContactMergeService::class);
        $api->allows('fields')->andReturn([]);
        $api->allows('tags')->andReturn([]);
        $this->app->bind(AmoContactMergeService::class, function ($app, array $parameters) use ($api) {
            $this->assertSame((int) $this->own->account_id, (int) $parameters['account']->id);

            return $api;
        });
        $page = Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])->assertSuccessful();
        $api->shouldNotHaveReceived('contact');
        $api->shouldReceive('contact')->with(761)->once()->andReturn(['id' => 761, 'account_id' => 101, 'name' => 'Текущий контакт']);
        $api->shouldReceive('contact')->with(762)->once()->andReturn(null);
        $page->mountTableAction('compareContacts', $op)->assertMountedActionModalSee(['Текущий контакт', 'Данные недоступны']);
        $api->shouldHaveReceived('contact')->with(761)->once();
        $page->unmountTableAction();
        $api->shouldHaveReceived('contact')->with(761)->once();
        $this->own->update(['enabled' => false]);
        $page->mountTableAction('compareContacts', $op)->assertMountedActionModalSee('Данные недоступны')
            ->assertMountedActionModalDontSee('Текущий контакт');
        $this->assertSame('analyzed', $op->fresh()->status);
        $this->assertNull($op->fresh()->before);
        Queue::assertNothingPushed();
    }

    public function test_skipped_history_comparison_uses_indexed_cards_without_reading_live_contacts(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $op = $this->operation($this->own, 781);
        $op->update(['status' => 'skipped', 'unmerge_hash' => null]);
        $api = $this->app->make(AmoContactMergeService::class);
        $api->shouldNotReceive('contact');
        $api->shouldReceive('contacts')->with(1, 100)->once()->andReturn(['next_page' => null, 'contacts' => [
            ['id' => 781, 'account_id' => 101, 'name' => 'Indexed primary'],
            ['id' => 782, 'account_id' => 101, 'name' => 'Indexed secondary'],
        ]]);
        $discovery = app(Discovery::class);
        $discovery->scanBatch($discovery->reindex($this->own));
        $this->assertDatabaseCount('contact_merge_index', 2);
        Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->assertDontSee(['Indexed primary', 'Indexed secondary'], true, false)
            ->mountTableAction('compareContacts', $op)
            ->assertMountedActionModalSee(['Indexed primary', 'Indexed secondary'])
            ->assertMountedActionModalDontSee(['Из базы виджета', 'Открыть']);
        $this->assertSame('skipped', $op->fresh()->status);
    }

    public function test_removed_secondary_in_skipped_pair_uses_only_this_installations_saved_merge(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $pair = $this->operation($this->own, 801);
        $pair->update(['status' => 'skipped', 'unmerge_hash' => null]);
        foreach ([801, 802] as $id) {
            $this->operation($this->own, $id - 1)->update(['before' => [
                $id => ['id' => $id, 'account_id' => 101, 'name' => 'Снимок '.$id],
            ]]);
            $this->operation($this->other, $id - 1)->update(['before' => [
                $id => ['id' => $id, 'account_id' => 102, 'name' => 'Чужие данные'],
            ]]);
        }
        $this->app->make(AmoContactMergeService::class)->shouldNotReceive('contact');
        Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id])
            ->mountTableAction('compareContacts', $pair)
            ->assertMountedActionModalSee(['Снимок 801', 'Снимок 802', 'Снимок из другой склейки'])
            ->assertMountedActionModalSeeHtml('href="https://panel-1.amocrm.ru/contacts/detail/800"')
            ->assertMountedActionModalDontSee('Чужие данные');
    }

    public function test_comparison_links_to_the_common_surviving_contact_only_while_the_merges_are_confirmed(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->app->make(AmoContactMergeService::class)->shouldNotReceive('contact');
        $pair = $this->operation($this->own, 811);
        $pair->update(['status' => 'skipped', 'unmerge_hash' => null, 'before' => [
            811 => ['id' => 811, 'account_id' => 101], 812 => ['id' => 812, 'account_id' => 101],
        ]]);
        $this->operation($this->own, 810);
        $right = $this->operation($this->own, 810);
        $right->update(['secondary_id' => 812]);
        $this->operation($this->other, 809);
        $this->operation($this->own, 809)->update(['amo_account_id' => 987]);
        $page = Livewire::test(ContactMergeHistory::class, ['record' => $this->own->id]);
        $page->mountTableAction('compareContacts', $pair)
            ->assertMountedActionModalSeeHtml('href="https://panel-1.amocrm.ru/contacts/detail/810"')
            ->unmountTableAction();

        $next = $this->operation($this->own, 809);
        $page->mountTableAction('compareContacts', $pair)
            ->assertMountedActionModalSeeHtml('href="https://panel-1.amocrm.ru/contacts/detail/809"')
            ->unmountTableAction();
        $next->update(['status' => 'undone']);
        $page->mountTableAction('compareContacts', $pair)
            ->assertMountedActionModalSeeHtml('href="https://panel-1.amocrm.ru/contacts/detail/810"')
            ->unmountTableAction();
        $right->update(['status' => 'undone']);
        $page->mountTableAction('compareContacts', $pair)
            ->assertMountedActionModalDontSee('Открыть')
            ->assertMountedActionModalDontSeeHtml('/contacts/detail/');
        Queue::assertNothingPushed();
    }

    public function test_result_link_requires_a_confirmed_unambiguous_merge_and_a_valid_account_host(): void
    {
        $history = app(HistoryContacts::class);
        $pair = $this->operation($this->own, 821);
        $pair->update(['status' => 'review']);
        $this->assertNull($history->resultUrl($this->own, $pair));
        $pair->update(['event_id' => '92']);
        $this->assertSame('https://panel-1.amocrm.ru/contacts/detail/821', $history->resultUrl($this->own, $pair));
        $pair->update(['undo_submitted_at' => now()]);
        $this->assertNull($history->resultUrl($this->own, $pair));
        $pair->update(['status' => 'merged', 'undo_submitted_at' => null]);
        $conflict = $this->operation($this->own, 820);
        $conflict->update(['secondary_id' => 822]);
        $this->assertNull($history->resultUrl($this->own, $pair));
        $conflict->update(['primary_id' => 822, 'secondary_id' => 821]);
        $this->assertNull($history->resultUrl($this->own, $pair));
        $conflict->update(['status' => 'undone']);
        $this->own->account->subdomain = 'invalid.example/path';
        $this->assertNull($history->resultUrl($this->own, $pair));
    }

    public function test_native_history_metrics_only_count_the_current_installation_and_keep_restored_merges(): void
    {
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        foreach (['merged', 'undo_queued', 'undone', 'analyzed', 'failed', 'review'] as $status) {
            $this->operation($this->own, 121)->update(['status' => $status]);
        }
        $this->operation($this->other, 200);
        $this->operation($this->own, 300)->update(['amo_account_id' => 987]);
        $this->operation($this->own, 400)->update(['status' => 'review', 'event_id' => 55]);

        $widget = Livewire::test(ContactMergeHistoryStats::class, ['settingId' => $this->own->id])
            ->assertSuccessful()->assertSee('Отменено 1');
        $stats = $widget->instance()->getSectionContentComponent()->getDefaultChildComponents();
        $values = collect($stats)->mapWithKeys(fn ($stat) => [$stat->getLabel() => (int) $stat->getValue()])->all();
        $this->assertSame([
            'Контактов в индексе' => 0, 'Найдено при анализе' => 1, 'Подтверждённые склейки' => 4, 'Требуют внимания' => 3,
        ], $values);
        Livewire::test(ContactMergeHistoryStats::class, ['settingId' => $this->other->id])->assertNotFound();
        $this->own->update(['account_id' => null]);
        $empty = Livewire::test(ContactMergeHistoryStats::class, ['settingId' => $this->own->id])
            ->assertSuccessful()->instance()->getSectionContentComponent()->getDefaultChildComponents();
        $this->assertSame([0, 0, 0, 0], array_map(fn ($stat) => (int) $stat->getValue(), $empty));
    }

    public function test_trial_is_scoped_to_this_subscription_and_only_disables_merging(): void
    {
        (require database_path('migrations/2026_06_14_020000_create_manual_subscription_tables.php'))->up();
        $this->actingAs(User::findOrFail(1));
        $trial = ['widget' => 'contact-merge', 'status' => WidgetSubscription::STATUS_TRIAL,
            'starts_at' => today()->subDay(), 'ends_at' => today()->addDays(6)];
        WidgetSubscription::create(['user_id' => 1] + $trial);
        WidgetSubscription::create(['user_id' => 1, 'widget' => 'sqns', 'status' => WidgetSubscription::STATUS_ACTIVE]);
        WidgetSubscription::create(['user_id' => 2] + $trial);
        $this->operation($this->other, 300);
        $this->operation($this->own, 310)->update(['submitted_at' => now()->subDays(3)]);
        foreach (['analyzed', 'failed', 'skipped', 'queued'] as $i => $status) {
            $this->operation($this->own, 320 + $i)->update(['status' => $status]);
        }
        $this->getJson(self::URL.'statistics')->assertOk()->assertJsonPath('trial.limit', 100)
            ->assertJsonPath('trial.remaining', 100);
        $this->postJson(self::URL.'scans', ['mode' => 'merge', 'scope' => 'limited', 'limit' => 101])
            ->assertUnprocessable()->assertJsonValidationErrors('limit');
        for ($i = 1; $i <= 100; $i++) {
            $this->operation($this->own, 2 * $i)->update(['archived_at' => now()]);
        }
        $this->getJson(self::URL.'statistics')->assertOk()->assertJsonPath('trial.remaining', 0);
        $this->getJson(self::URL.'settings')->assertOk()->assertJsonPath('write_enabled', true);
        $this->postJson(self::URL.'scans', ['mode' => 'merge', 'trial' => null])->assertUnprocessable()
            ->assertJsonPath('errors.mode.0', TrialLimit::EXHAUSTED);
        Queue::assertNotPushed(ScanContacts::class);
        $this->postJson(self::URL.'scans', ['mode' => 'analyze'])->assertAccepted();
        $this->assertSame(99, TrialLimit::remaining($this->other));

        WidgetSubscription::create(['user_id' => 1, 'widget' => 'contact-merge', 'status' => WidgetSubscription::STATUS_ACTIVE]);
        $this->getJson(self::URL.'statistics')->assertOk()->assertJsonStructure(['trial'])->assertJsonPath('trial', null);
    }

    public function test_expired_subscription_blocks_scan_undo_and_settings_changes(): void
    {
        $this->actingAs(User::findOrFail(1));
        $one = $this->operation($this->own, 7);
        DB::table('apps')->where('user_id', 1)->update(['expires_tariff_at' => now()->subDay()->toDateString()]);
        $this->getJson(self::URL.'settings')->assertOk()->assertJsonPath('write_enabled', false);
        $this->putJson(self::URL.'settings', ['active' => true, 'settings' => $this->own->options()])->assertForbidden();
        $this->postJson(self::URL.'undo', ['ids' => [$one->id]])->assertForbidden();
        $this->postJson(self::URL.'scans', ['mode' => 'analyze'])->assertUnprocessable();
        $this->assertSame('merged', $one->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_new_catalog_installation_uses_shared_oauth_and_activates_platform_trial_once(): void
    {
        DB::table('users')->insert(['id' => 3]);
        DB::table('accounts')->insert(['id' => 3, 'user_id' => 3, 'widget' => 'default', 'amo_account_id' => null,
            'subdomain' => 'panel-3', 'refresh_token' => 'fixture']);
        $this->actingAs(User::findOrFail(3));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->post(route('integrations.connect', ['widget' => 'contact-merge']))->assertRedirect();
        $setting = Setting::where('user_id', 3)->firstOrFail();
        $this->assertNull($setting->account_id);
        Livewire::test(ManageContactMerge::class, ['record' => $setting->id])->assertSee('data-connect-shared', false);

        $client = Mockery::mock(Client::class);
        $client->shouldReceive('requestV4')->twice()->with('GET', '/api/v4/account')
            ->andReturn(['id' => 103, 'subdomain' => 'panel-3']);
        $this->app->bind(Client::class, fn () => $client);
        $this->postJson(self::URL.'connect-shared')->assertOk()->assertJsonPath('write_enabled', true);
        $this->assertSame(103, $setting->fresh()->account->amo_account_id);
        $expiry = $setting->app()->value('expires_tariff_at');
        $this->assertTrue($setting->fresh()->active);
        $this->travel(1)->days();
        $this->postJson(self::URL.'connect-shared')->assertOk()->assertJsonPath('write_enabled', true);
        $this->assertSame($expiry, $setting->app()->value('expires_tariff_at'));
        $this->postJson(self::URL.'scans', ['mode' => 'analyze'])->assertAccepted();
    }

    public function test_shared_connection_verifies_remote_identity_and_binds_only_the_logged_in_owner(): void
    {
        $this->actingAs(User::findOrFail(1));
        $this->own->update(['account_id' => null]);
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('requestV4')->twice()->with('GET', '/api/v4/account')->andReturn(
            ['id' => 102, 'subdomain' => 'panel-2'],
            ['id' => 101, 'subdomain' => 'panel-1'],
        );
        $this->app->bind(Client::class, function ($app, $parameters) use ($client) {
            $this->assertSame(1, (int) $parameters['account']->user_id);

            return $client;
        });
        $this->postJson(self::URL.'connect-shared', ['account_id' => 2])->assertConflict();
        $this->assertNull($this->own->fresh()->account_id);
        $this->postJson(self::URL.'connect-shared', ['account_id' => 2])->assertOk()
            ->assertJsonPath('account', 'panel-1')->assertJsonPath('write_enabled', true);
        $this->assertSame(1, $this->own->fresh()->account_id);
        $this->assertSame(2, $this->other->fresh()->account_id);
    }

    public function test_new_shared_oauth_returns_to_setting_binds_verified_account_and_consumes_state(): void
    {
        DB::table('users')->insert(['id' => 3]);
        $this->actingAs(User::findOrFail(3));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->post(route('integrations.connect', ['widget' => 'contact-merge']))->assertRedirect();
        $setting = Setting::where('user_id', 3)->firstOrFail();
        $this->assertSame(App::STATE_CREATED, $setting->app->status);
        (require database_path('migrations/2026_04_05_120000_create_api_requests_table.php'))->up();
        $callback = $this->beginSharedAuthorization('panel-3');
        Http::fake([
            'https://panel-3.amocrm.ru/oauth2/access_token' => Http::response([
                'access_token' => 'access-fixture', 'refresh_token' => 'refresh-fixture', 'expires_in' => 86400,
            ]),
            'https://panel-3.amocrm.ru/api/v4/account' => Http::response(['id' => 103, 'subdomain' => 'panel-3']),
        ]);
        $this->get($callback)->assertRedirect(ContactMergeResource::getUrl('edit', [
            'record' => $setting->id, 'amocrm_auth' => 'success',
        ], panel: 'app'));
        $account = $setting->fresh()->account;
        $this->assertNotNull($account);
        $this->assertSame(103, $account->amo_account_id);
        $this->assertSame(App::STATE_ACTIVE, $setting->fresh()->app->status);
        $this->assertSame('default', $account->widget);
        $this->assertSame('shared-client', $account->client_id);
        $this->assertSame('shared-secret', $account->client_secret);
        $this->assertTrue($account->active);
        Http::assertSent(fn ($r) => $r->url() === 'https://panel-3.amocrm.ru/oauth2/access_token'
            && $r['redirect_uri'] === 'https://panel.example/api/amocrm/redirect'
            && $r['client_id'] === 'shared-client' && $r['code'] === 'fixture-code');
        $this->get($callback)->assertGone();
        $this->assertDatabaseCount('api_requests', 0);
        Http::assertSentCount(2);
    }

    public function test_inactive_shared_slot_can_reconnect_only_to_its_previous_amo_account(): void
    {
        $this->actingAs(User::findOrFail(1));
        DB::table('accounts')->where('id', 1)->update(['active' => false, 'refresh_token' => null]);
        Http::fake([
            '*/oauth2/access_token' => Http::response(['access_token' => 'fixture', 'refresh_token' => 'fixture']),
            '*/api/v4/account' => Http::sequence()
                ->push(['id' => 908, 'subdomain' => 'panel-1'])
                ->push(['id' => 101, 'subdomain' => 'panel-1']),
        ]);
        $expiry = now()->subDay()->toDateString();
        $this->own->app()->update(['expires_tariff_at' => $expiry]);
        $this->get($this->beginSharedAuthorization())->assertRedirectContains('amocrm_auth=error');
        $this->assertFalse($this->own->fresh()->account->active);
        $this->assertSame(101, $this->own->fresh()->account->amo_account_id);
        $this->get($this->beginSharedAuthorization())->assertRedirectContains('amocrm_auth=success');
        $this->assertTrue($this->own->fresh()->account->active);
        $this->assertSame($expiry, $this->own->fresh()->app->expires_tariff_at);
        $this->getJson(self::URL.'settings')->assertJsonPath('write_enabled', false);
        $this->assertSame(1, $this->own->fresh()->account->id);
    }

    public function test_callback_from_another_browser_cannot_exchange_the_grant(): void
    {
        $this->actingAs(User::findOrFail(1));
        DB::table('accounts')->where('id', 1)->update(['active' => false]);
        $callback = $this->beginSharedAuthorization();
        $this->withCookie(config('session.cookie'), str_repeat('x', 40))->get($callback)->assertForbidden();
        Http::assertNothingSent();
    }

    private function beginSharedAuthorization(string $domain = 'panel-1'): string
    {
        config(['services.amocrm.client_id' => 'shared-client', 'services.amocrm.client_secret' => 'shared-secret',
            'services.amocrm.redirect_uri' => 'https://panel.example/api/amocrm/redirect']);
        $started = $this->postJson(self::URL.'connect-shared')->assertOk();
        $this->withCookie(config('session.cookie'), $started->getCookie(config('session.cookie'))->getValue());
        $url = $started->json('authorization_url');
        $this->assertSame('www.amocrm.ru', parse_url($url, PHP_URL_HOST));
        parse_str(parse_url($url, PHP_URL_QUERY), $options);
        $this->assertSame('shared-client', $options['client_id']);

        return '/api/amocrm/redirect?'.http_build_query([
            'state' => $options['state'], 'referer' => $domain.'.amocrm.ru', 'code' => 'fixture-code',
        ]);
    }
}
