<?php

namespace Tests\Unit\Workflows;

use App\Models\User;
use App\Models\Workflows\Workflow;
use App\Services\Workflows\WorkflowAmoCrmSalesBotService;
use App\Services\Workflows\WorkflowEditorAssets;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowEditorAssetsTest extends TestCase
{
    private const NAVIGATE = ['X-Livewire-Navigate' => '1'];

    protected function setUp(): void
    {
        parent::setUp();
        WorkflowListDatabase::prepare();
        (require database_path('migrations/2023_08_23_115216_create_notifications_table.php'))->up();
        Schema::table('users', fn (Blueprint $table) => $table->boolean('active')->default(true));
        Schema::table('workflow_runs', fn (Blueprint $table) => $table->json('context_data')->nullable());
        Schema::create('amocrm_fields', function (Blueprint $table): void {
            $table->id();
            $table->integer('user_id');
            $table->integer('field_id');
            $table->string('entity_type');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('active')->default(true);
        });
        Http::preventStrayRequests();
        $this->actingAs(User::findOrFail(1));
        $this->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        (new Workflow)->forceFill([
            'id' => 1, 'user_id' => 1, 'name' => 'Только один поток', 'is_active' => false,
            'trigger_type' => 'webhook',
            'definition' => [
                'trigger' => ['type' => 'digital-pipeline', 'name' => 'Личный триггер', 'config' => []],
                'actions' => [['id' => 'delay1', 'type' => 'workflow_delay', 'name' => 'Своя пауза', 'config' => ['seconds' => 11]]],
            ],
        ])->saveQuietly();
    }

    public function test_list_prepares_shared_templates_and_only_the_requested_graph_is_rendered_on_navigation(): void
    {
        $list = $this->get('/panel/workflows')->assertOk()->assertSee('preloadWorkflowEditor', false);
        $url = WorkflowEditorAssets::url();
        $list->assertSee($url, false)->assertSee('wire:navigate:scroll', false)
            ->assertDontSee('data-workflow-draft-template=', false);
        $this->assertMatchesRegularExpression('~<a\b(?=[^>]*href="[^"]*/panel/workflows/1/edit")(?=[^>]*\bwire:navigate(?!\.))~', $list->getContent());
        $response = $this->getJson($url)->assertOk()->assertDontSee('Личный триггер')->assertDontSee('Своя пауза');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $assets = $response->json();
        $this->assertArrayNotHasKey('sources', $assets['inspector']);
        $this->assertArrayNotHasKey('connections', $assets['catalog']);
        $this->assertStringContainsString('data-workflow-draft-template="action:workflow_delay"', $assets['templates']);
        $this->assertStringContainsString('workflow-node-library__catalog', $assets['library']);
        $this->assertArrayHasKey('action:workflow_delay', $assets['inspector']['schemas']);
        $this->assertEmpty($assets['inspector']['schemas']['trigger:generic-webhook'] ?? []);

        $path = '/panel/workflows/1/edit';
        $warm = $this->get($path, self::NAVIGATE)->assertOk()->assertSee($url, false)
            ->assertSee('returnToWorkflowList($event)', false)
            ->assertSee('Личный триггер')->assertSee('Своя пауза')
            ->assertDontSee('data-workflow-draft-template=', false)->assertDontSee('workflow-node-library__catalog', false);
        $cold = $this->get($path)->assertOk()->assertSee('data-workflow-draft-template=', false)
            ->assertSee('workflow-node-library__catalog', false);
        $this->assertLessThan(strlen($cold->getContent()) / 2, strlen($warm->getContent()));
        $bootstrap = function ($response): array {
            $this->assertSame(1, preg_match('~data-local-inspector-boot[^>]*>(.*?)</script>~s', $response->getContent(), $match));
            return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        };
        $local = $bootstrap($warm);
        $this->assertSame(['schemas', 'sources'], array_keys($local));
        $this->assertSame(['trigger:generic-webhook'], array_keys($local['schemas']));
        $local['schemas'] += $assets['inspector']['schemas'];
        $this->assertEquals($bootstrap($cold), $local + $assets['inspector']);

        Workflow::whereKey(1)->update(['name' => 'Новое имя из базы']);
        $this->get($path, self::NAVIGATE)->assertOk()->assertSee('Новое имя из базы')->assertSee($url, false);
        $this->get('/panel/workflows/create', self::NAVIGATE)->assertOk()->assertSee($url, false)
            ->assertDontSee('Личный триггер')->assertDontSee('data-workflow-draft-template=', false);
        Http::assertNothingSent();
    }

    public function test_preloading_and_opening_a_flow_do_not_request_remote_salesbot_options(): void
    {
        $bots = $this->createMock(WorkflowAmoCrmSalesBotService::class);
        $bots->expects($this->never())->method('options');
        $this->app->instance(WorkflowAmoCrmSalesBotService::class, $bots);
        $flow = Workflow::findOrFail(1);
        $flow->definition = [
            'trigger' => ['type' => 'manual', 'config' => []],
            'actions' => [['id' => 'bot', 'type' => 'amocrm_start_salesbot', 'config' => []]],
        ];
        $flow->saveQuietly();
        $this->get('/panel/workflows')->assertOk();
        $this->getJson(WorkflowEditorAssets::url())->assertOk();
        $this->get('/panel/workflows/1/edit', self::NAVIGATE)->assertOk();
        Http::assertNothingSent();
    }

    public function test_account_switch_and_dictionary_refresh_invalidate_the_preload(): void
    {
        $this->get('/panel/workflows')->assertOk();
        $url = WorkflowEditorAssets::url();
        WorkflowEditorAssets::invalidate();
        session()->save();
        $this->assertNotSame($url, WorkflowEditorAssets::url());
        $this->getJson($url)->assertStatus(409);
        $current = WorkflowEditorAssets::url();
        DB::table('accounts')->insert([
            'user_id' => 1, 'widget' => 'workflows', 'client_id' => 'workflow-test-client',
            'active' => true, 'subdomain' => 'new-account',
        ]);
        $this->getJson($current)->assertStatus(409);
        $current = WorkflowEditorAssets::url();
        $this->actingAs(User::findOrFail(2));
        $this->getJson($current)->assertStatus(409);
        $this->getJson(WorkflowEditorAssets::url())->assertOk();
        auth()->forgetGuards();
        $this->getJson($current)->assertUnauthorized();
    }
}
