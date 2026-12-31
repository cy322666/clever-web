<?php

namespace Tests\Unit\Workflows;

use App\Models\Core\Account;
use App\Models\User;
use App\Models\Workflows\Workflow;
use App\Services\amoCRM\Client;
use App\Services\Workflows\WorkflowNodeReferences;
use App\Workflows\Actions\WorkflowTriggerConditionVariableCatalog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Support\WorkflowBrowserDatabase;
use Tests\Support\WorkflowCanvasFixture;
use Tests\TestCase;

class WorkflowConditionDictionariesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowBrowserDatabase::prepare();
        Schema::table('amocrm_staffs', static function (Blueprint $table): void {
            $table->integer('group_id')->nullable();
            $table->string('group_name')->nullable();
        });
        $this->actingAs(User::findOrFail(1));
        Http::preventStrayRequests();
    }

    public function test_inspector_reuses_own_reference_rows_and_refreshes_departments_and_sorted_stages(): void
    {
        DB::table('amocrm_staffs')->insert([
            ['user_id' => 1, 'staff_id' => 10, 'name' => 'Анна', 'group_id' => 51, 'group_name' => 'Продажи', 'active' => true],
            ['user_id' => 1, 'staff_id' => 11, 'name' => 'Борис', 'group_id' => 0, 'group_name' => '', 'active' => true],
            ['user_id' => 1, 'staff_id' => 12, 'name' => 'Бывший', 'group_id' => 51, 'group_name' => 'Продажи', 'active' => false],
            ['user_id' => 2, 'staff_id' => 10, 'name' => 'Чужой', 'group_id' => 52, 'group_name' => 'Другой', 'active' => true],
        ]);
        foreach ([[1, 21, 142, 100], [1, 21, 501, 10], [1, 22, 142, 100], [1, 23, 502, 10], [2, 24, 503, 10]] as [$user, $pipeline, $stage, $sort]) {
            DB::table('amocrm_statuses')->insert([
                'user_id' => $user, 'pipeline_id' => $pipeline, 'pipeline_name' => 'Воронка '.$pipeline, 'is_archive' => $pipeline === 23,
                'status_id' => $stage, 'name' => 'Этап '.$stage, 'sort' => $sort,
            ]);
        }

        $page = Livewire::test(WorkflowCanvasFixture::class)->instance();
        WorkflowTriggerConditionVariableCatalog::systemIdGroups();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $data = WorkflowTriggerConditionVariableCatalog::conditionDictionaries();
        $this->assertSame([], DB::getQueryLog());
        $this->assertSame($data, $page->workflowInspectorBootstrap()['conditionDictionaries']);
        $this->assertSame([
            ['id' => '10', 'name' => 'Анна', 'group_id' => '51', 'group_name' => 'Продажи'],
            ['id' => '11', 'name' => 'Борис', 'group_id' => null, 'group_name' => ''],
        ], $data['staff']);
        $this->assertSame(['21', '22'], array_column($data['pipelines'], 'id'));
        $this->assertSame(['501', '142'], array_column($data['pipelines'][0]['statuses'], 'id'));
        $this->assertSame(['142'], array_column($data['pipelines'][1]['statuses'], 'id'));

        DB::table('amocrm_staffs')->where('user_id', 1)->update(['group_id' => 70, 'group_name' => 'Поддержка']);
        DB::table('amocrm_statuses')->where('status_id', 501)->update(['active' => false]);
        $this->assertSame($data, $page->workflowInspectorBootstrap()['conditionDictionaries']);
        $page->callHasWorkflowDraftReferences('refreshWorkflowReference');
        $fresh = $page->workflowInspectorBootstrap()['conditionDictionaries'];
        $this->assertSame('70', $fresh['staff'][0]['group_id']);
        $this->assertSame(['142'], array_column($fresh['pipelines'][0]['statuses'], 'id'));
        Http::assertNothingSent();
    }

    public function test_explicit_condition_refresh_updates_group_membership_in_the_users_request_for_the_owner_only(): void
    {
        DB::table('accounts')->insert(['id' => 1, 'user_id' => 1, 'widget' => 'workflows', 'client_id' => 'workflow-test-client',
            'subdomain' => 'test', 'active' => true, 'refresh_token' => 'test']);
        foreach ([1, 2] as $user) {
            DB::table('amocrm_staffs')->insert(['user_id' => $user, 'staff_id' => 10, 'name' => 'Анна', 'group_id' => 51, 'group_name' => 'Продажи']);
        }
        $client = $this->createMock(Client::class);
        $client->expects($this->exactly(2))->method('requestV4')->willReturnCallback(function ($method, $path, $payload, $query) {
            $this->assertSame('GET', $method);
            if ($path === '/api/v4/users') {
                $this->assertSame('group', $query['with']);
                return ['_embedded' => ['users' => [
                    ['id' => 10, 'name' => 'Анна', 'rights' => ['group_id' => 70], '_embedded' => ['groups' => [['id' => 70, 'name' => 'Поддержка']]]],
                ]]];
            }
            $this->assertSame('/api/v4/leads/pipelines', $path);
            return ['_embedded' => ['pipelines' => [
                ['id' => 21, 'name' => 'Продажи', '_embedded' => ['statuses' => [['id' => 142, 'name' => 'Успех']]]],
            ]]];
        });
        $this->app->instance(WorkflowNodeReferences::class, new class($client) extends WorkflowNodeReferences {
            public function __construct(private Client $api) {}
            protected function client(Account $account): Client { return $this->api; }
        });
        $flow = Workflow::create(['user_id' => 1, 'name' => 'Проверка', 'definition' => ['actions' => []]]);
        $url = '/workflow-editor/'.$flow->id.'/references';
        $request = ['type' => 'control-condition', 'refresh' => true];
        $this->postJson($url, $request)->assertOk()
            ->assertJsonPath('conditionDictionaries.staff.0.group_id', '70')
            ->assertJsonPath('conditionDictionaries.staff.0.group_name', 'Поддержка')
            ->assertJsonPath('conditionDictionaries.pipelines.0.statuses.0.id', '142')
            ->assertJsonPath('users.10', 'Анна')
            ->assertJsonPath('statuses.0.pipeline_id', 21);
        $this->actingAs(User::findOrFail(2));
        $this->postJson($url, $request)->assertNotFound();
        $this->assertSame(51, DB::table('amocrm_staffs')->where('user_id', 2)->value('group_id'));
        Http::assertNothingSent();
    }
}
