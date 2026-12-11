<?php

namespace Tests\Unit\Workflows;

use App\Models\Core\Account;
use App\Services\Workflows\WorkflowAmoCrmActionExecutor;
use App\Services\Workflows\WorkflowAmoReadCatalog;
use App\Services\Workflows\WorkflowOutputView;
use Illuminate\Support\Facades\Http;
use Tests\Support\WorkflowCanvasDatabase;
use Tests\TestCase;

class WorkflowReadCatalogTest extends TestCase
{
    public function test_new_query_catalog_excludes_removed_sections_and_field_groups(): void
    {
        $available = WorkflowAmoReadCatalog::availableOperations();
        $this->assertSame(['Сделки', 'Контакты', 'Компании', 'Покупатели', 'Задачи', 'Примечания', 'Теги', 'Списки и товары', 'События', 'Другое'], array_keys(WorkflowAmoReadCatalog::options()));
        foreach ($available as $item) {
            $this->assertNotContains($item['group'], ['Неразобранное', 'Воронки', 'Аккаунт', 'Источники', 'Беседы']);
            $this->assertStringNotContainsString('/custom_fields/groups', $item['path']);
        }
        $this->assertArrayHasKey('contacts.custom_fields', $available);
        $this->assertArrayNotHasKey('contacts.custom_fields.one', $available);
        $this->assertSame([
            'contacts.custom_fields' => 'Список',
            'contacts.custom_fields.one' => 'По ID',
        ], WorkflowAmoReadCatalog::variantOptions('contacts.custom_fields'));
        $this->assertArrayHasKey('contacts.list', $available);
        $this->assertArrayNotHasKey('contacts.one', $available);
        $this->assertSame(['contacts.list' => 'Список', 'contacts.one' => 'По ID'], WorkflowAmoReadCatalog::variantOptions('contacts.one'));
        $this->assertArrayHasKey('contacts.one', WorkflowAmoReadCatalog::operations());
    }

    public function test_notes_and_tags_have_dedicated_sections_and_keep_entity_context(): void
    {
        $available = WorkflowAmoReadCatalog::availableOperations();
        $options = WorkflowAmoReadCatalog::options();
        foreach (['leads'=>'Сделки', 'contacts'=>'Контакты', 'companies'=>'Компании', 'customers'=>'Покупатели'] as $entity => $label) {
            $notes = $entity.'.notes.all';
            $this->assertSame('Примечания', $available[$notes]['group']);
            $this->assertSame($label, $available[$notes]['entity_group']);
            $this->assertSame([
                $entity.'.notes.all' => 'Все примечания',
                $entity.'.notes.one' => 'По ID примечания',
                $entity.'.notes' => 'Примечания сущности',
                $entity.'.notes.entity.one' => 'По сущности и ID примечания',
            ], WorkflowAmoReadCatalog::variantOptions($entity.'.notes.entity.one'));
            $this->assertArrayHasKey($notes, $options['Примечания']);
            $this->assertArrayNotHasKey($entity.'.notes.one', $available);
            $tags = $entity.'.tags';
            $this->assertSame('Теги', $available[$tags]['group']);
            $this->assertSame($label, $available[$tags]['entity_group']);
        }
        $this->assertCount(4, $options['Примечания']);
        $this->assertCount(4, $options['Теги']);
    }

    public function test_removed_queries_cannot_be_added_but_saved_queries_remain_editable(): void
    {
        $page = \Livewire\Livewire::test(\Tests\Support\WorkflowCanvasFixture::class);
        $original = $page->get('workflowActions');
        $selectable = [];
        foreach (WorkflowAmoReadCatalog::availableOperations() as $item) $selectable += array_fill_keys(array_keys($item['variants']), true);
        foreach (array_diff_key(WorkflowAmoReadCatalog::operations(), $selectable) as $key => $item) {
            $page->call('selectReadOperation', $key)->assertSet('workflowActions', $original);
        }

        $config = ['operation'=>'contacts.custom_fields.groups.one', 'id'=>42, 'body_mode'=>'fields', 'parameters'=>[]];
        $page = \Livewire\Livewire::test(\Tests\Support\WorkflowCanvasFixture::class, ['workflowActions'=>[
            ['id'=>'legacy','type'=>'amocrm_read','config'=>$config],
        ]])->call('openWorkflowActionEditor','legacy')->assertSet('mountedActions.0.data.id',42)
            ->call('callMountedAction')->assertHasNoErrors();
        $this->assertSame('/api/v4/contacts/custom_fields/groups/42', WorkflowAmoReadCatalog::build($page->get('workflowActions')[0]['config'])['path']);
        Http::assertNothingSent();
    }

    public function test_regrouped_queries_can_be_added_with_unambiguous_node_names(): void
    {
        foreach (['contacts.tags'=>'Контакты · Теги', 'leads.notes.all'=>'Сделки · Примечания'] as $key => $name) {
            $page = \Livewire\Livewire::test(\Tests\Support\WorkflowCanvasFixture::class)
                ->call('openDetachedActionPalette')->call('selectReadOperation', $key);
            $nodes = \App\Services\Workflows\WorkflowGraph::nodes($page->get('workflowActions'));
            $action = end($nodes)['step'];
            $this->assertSame('amocrm_read', $action['type']);
            $this->assertSame($key, $action['config']['operation']);
            $this->assertSame($name, $action['name']);
        }
        Http::assertNothingSent();
    }

    public function test_customer_transactions_and_all_list_id_pairs_are_single_catalog_items(): void
    {
        $available = WorkflowAmoReadCatalog::availableOperations();
        $this->assertSame([
            'transactions.list' => 'Все транзакции',
            'transactions.one' => 'Транзакция по ID',
            'customer_transactions.list' => 'Транзакции покупателя',
            'customer_transactions.one' => 'Транзакция покупателя по ID',
        ], WorkflowAmoReadCatalog::variantOptions('customer_transactions.one'));
        $this->assertArrayHasKey('transactions.list', $available);
        foreach (['transactions.one', 'customer_transactions.list', 'customer_transactions.one'] as $duplicate) {
            $this->assertArrayNotHasKey($duplicate, $available);
        }

        foreach ($available as $key => $item) {
            foreach (array_keys($item['variants']) as $variant) {
                if ($variant === $key) continue;
                $this->assertArrayNotHasKey($variant, $available);
            }
        }
    }

    public function test_combined_entity_node_switches_from_list_to_id_inside_the_editor(): void
    {
        $page = \Livewire\Livewire::test(\Tests\Support\WorkflowCanvasFixture::class)
            ->call('openDetachedActionPalette', 'query')
            ->call('selectReadOperation', 'contacts.list');
        $nodes = \App\Services\Workflows\WorkflowGraph::nodes($page->get('workflowActions'));
        $action = end($nodes)['step'];

        $page->call('openWorkflowActionEditor', $action['id'])
            ->assertSet('mountedActions.0.data.operation', 'contacts.list')
            ->assertSet('mountedActions.0.data.operation_variant', 'contacts.list')
            ->set('mountedActions.0.data.operation_variant', 'contacts.one')
            ->set('mountedActions.0.data.id', '42')
            ->call('callMountedAction')
            ->assertHasNoErrors();

        $config = \App\Services\Workflows\WorkflowGraph::nodes($page->get('workflowActions'))['action:'.$action['id']]['step']['config'];
        $this->assertSame('contacts.one', $config['operation']);
        $this->assertSame('/api/v4/contacts/42', WorkflowAmoReadCatalog::build($config)['path']);
        $this->assertArrayNotHasKey('operation_variant', $config);
    }

    public function test_deal_read_keeps_saved_request_parameters_without_response_presets(): void
    {
        foreach (['leads.one', 'leads.list'] as $operation) {
            $this->assertSame([], WorkflowAmoReadCatalog::withOptions($operation));
        }

        $page = \Livewire\Livewire::test(\Tests\Support\WorkflowCanvasFixture::class, ['workflowActions' => [
            ['id' => 'read', 'type' => 'amocrm_read', 'config' => [
                'operation' => 'leads.one', 'id' => '42', 'body_mode' => 'fields',
                'parameters' => [['name' => 'with', 'value' => 'contacts']],
            ]],
        ]])->call('openWorkflowActionEditor', 'read')
            ->call('callMountedAction')->assertHasNoErrors();

        $config = $page->get('workflowActions')[0]['config'];
        $this->assertSame('fields', $config['body_mode']);
        $this->assertArrayNotHasKey('with_preset', $config);
        $this->assertSame(['with' => 'contacts'], WorkflowAmoReadCatalog::build($config)['query']);
    }

    public function test_legacy_json_opens_as_parameters_with_an_identical_query_string(): void
    {
        $original = ['operation'=>'tasks.list', 'body_mode'=>'json', 'json_body'=>json_encode([
            'filter'=>['entity_type'=>'leads','entity_id'=>[42,43],'is_completed'=>false],
            'limit'=>50, 'empty'=>[], 'unset'=>null, 'variable'=>'{{lead.id}}',
        ])];
        $converted = WorkflowAmoReadCatalog::editorConfig($original);
        $this->assertSame('fields',$converted['body_mode']);
        $this->assertArrayNotHasKey('json_body',$converted);
        $this->assertSame(http_build_query(WorkflowAmoReadCatalog::build($original)['query']), http_build_query(WorkflowAmoReadCatalog::build($converted)['query']));
        $page = \Livewire\Livewire::test(\Tests\Support\WorkflowCanvasFixture::class, ['workflowActions'=>[
            ['id'=>'read','type'=>'amocrm_read','config'=>$original],
        ]])->call('openWorkflowActionEditor','read')->assertSet('mountedActions.0.data.body_mode','fields')
            ->call('callMountedAction')->assertHasNoErrors();
        $saved = $page->get('workflowActions')[0]['config'];
        $this->assertSame(http_build_query(WorkflowAmoReadCatalog::build($original)['query']), http_build_query(WorkflowAmoReadCatalog::build($saved)['query']));
    }

    public function test_dynamic_legacy_query_is_preserved_instead_of_silently_emptied(): void
    {
        $config = ['operation'=>'tasks.list','body_mode'=>'json','json_body'=>'{{ $json.query }}'];
        $this->assertSame($config,WorkflowAmoReadCatalog::editorConfig($config));
        \Livewire\Livewire::test(\Tests\Support\WorkflowCanvasFixture::class, ['workflowActions'=>[
            ['id'=>'read','type'=>'amocrm_read','config'=>$config],
        ]])->call('openWorkflowActionEditor','read')->assertSet('mountedActions.0.data.json_body','{{ $json.query }}')
            ->call('callMountedAction')->assertHasNoErrors()->assertSet('workflowActions.0.config.json_body','{{ $json.query }}');
    }

    protected function setUp(): void { parent::setUp(); WorkflowCanvasDatabase::prepare(); Http::preventStrayRequests(); }

    public function test_every_catalog_operation_builds_a_scoped_read_path(): void
    {
        $operations = WorkflowAmoReadCatalog::operations();
        $this->assertGreaterThan(70, count($operations));
        foreach ($operations as $key => $operation) {
            $request = WorkflowAmoReadCatalog::build(['operation' => $key, 'id' => 'abc123', 'entity_id' => 2, 'pipeline_id' => 3, 'catalog_id' => 4, 'request_path' => '/api/v4/leads']);
            $this->assertStringStartsWith('/api/v4/', $request['path']);
            $this->assertStringNotContainsString('{', $request['path']);
        }
    }

    public function test_structured_query_parameters_and_json_support_arrays(): void
    {
        $config = ['operation' => 'contacts.list', 'parameters' => [
            ['name' => 'filter[id][]', 'value' => [1, 2]], ['name' => 'filter[id][]', 'value' => 3], ['name' => 'limit', 'value' => 50],
        ]];
        $this->assertSame(['filter' => ['id' => [1, 2, 3]], 'limit' => 50], WorkflowAmoReadCatalog::build($config)['query']);
        $json = ['operation' => 'contacts.one', 'id' => 1, 'body_mode' => 'json', 'json_body' => '{"with":"leads"}'];
        $this->assertSame(['with' => 'leads'], WorkflowAmoReadCatalog::build($json)['query']);
    }

    public function test_filters_and_explicit_parameters_are_combined_in_one_request(): void
    {
        $request = WorkflowAmoReadCatalog::build([
            'operation'=>'contacts.list', 'body_mode'=>'builder', 'query'=>'Иван',
            'filters'=>[['field'=>'responsible_user_id','value'=>9]],
            'parameters'=>[
                ['name'=>'with','value'=>'leads'],
                ['name'=>'filter[id][]','value'=>[42,43]],
                ['name'=>'limit','value'=>25],
            ],
        ]);
        $this->assertSame('/api/v4/contacts',$request['path']);
        $this->assertSame('Иван',$request['query']['query']);
        $this->assertSame(['responsible_user_id'=>[9],'id'=>[42,43]],$request['query']['filter']);
        $this->assertSame('leads',$request['query']['with']);
        $this->assertSame(25,$request['query']['limit']);
        $this->assertSame(1,$request['query']['page']);
    }

    public function test_custom_requests_cannot_change_host_or_escape_the_api(): void
    {
        foreach (['https://evil.test/', '//evil.test/', '/api/v4/../oauth2', '/api/v4/%2e%2e/secrets', '/api/v4/leads?limit=1', '/api/v4/leads#bad', '/api/v4/leads/\\evil'] as $path) {
            try { WorkflowAmoReadCatalog::build(['operation' => 'custom', 'request_path' => $path]); $this->fail('Accepted '.$path); }
            catch (\InvalidArgumentException) { $this->addToAssertionCount(1); }
        }
    }

    public function test_read_executor_sends_only_get_and_does_not_follow_next_links(): void
    {
        Http::fake(['https://workflow-read.test/api/v4/contacts*' => Http::response(['_embedded' => ['contacts' => [['id' => 42]]], '_links' => ['next' => ['href' => 'https://evil.test/']]])]);
        $executor = app(WorkflowAmoCrmActionExecutor::class);
        $result = (new \ReflectionMethod($executor, 'readAmo'))->invoke($executor, (new Account)->forceFill(['endpoint' => 'https://workflow-read.test', 'access_token' => 'test-only']), ['operation' => 'contacts.list']);
        $this->assertTrue($result['success']);
        $this->assertSame(42, $result['output']['items'][0]['id']);
        $this->assertTrue($result['output']['has_more']);
        Http::assertSentCount(1);
        Http::assertSent(fn($request) => $request->method() === 'GET' && str_starts_with($request->url(), 'https://workflow-read.test/api/v4/contacts'));
    }

    public function test_deal_list_requests_expansions_and_batches_talks_for_the_current_page(): void
    {
        $firstTalk = ['talk_id' => 70, 'entity_id' => 42, 'entity_type' => 'lead'];
        $secondTalk = ['talk_id' => 71, 'entity_id' => 43, 'entity_type' => 'lead'];
        $next = ['next' => ['href' => 'https://outside.test/']];
        Http::preventStrayRequests();
        Http::fake([
            'https://workflow-read.test/api/v4/leads?*' => Http::response([
                '_links' => $next, '_embedded' => ['leads' => [['id' => 42], ['id' => 43]]],
            ]),
            'https://workflow-read.test/api/v4/talks?*' => Http::sequence()
                ->push(['_links' => $next, '_embedded' => ['talks' => [
                    $firstTalk,
                    ['talk_id' => 72, 'entity_id' => 999, 'entity_type' => 'lead'],
                    ['talk_id' => 73, 'entity_id' => 42, 'entity_type' => 'customer'],
                ]]])
                ->push(['_embedded' => ['talks' => [$firstTalk, $secondTalk]]]),
        ]);

        $output = $this->executeDealRead([
            'operation' => 'leads.list',
            'parameters' => [['name' => 'page', 'value' => 3], ['name' => 'with', 'value' => 'source, contacts,source']],
        ])['output'];

        $this->assertTrue($output['has_more']);
        $this->assertSame($output['items'], $output['data']['_embedded']['leads']);
        $this->assertSame([$firstTalk], WorkflowOutputView::value($output)[0]['talks']);
        $this->assertSame([$secondTalk], WorkflowOutputView::value($output)[1]['talks']);
        Http::assertSentCount(3);
        $recorded = Http::recorded();
        parse_str(parse_url($recorded[0][0]->url(), PHP_URL_QUERY), $leadQuery);
        $this->assertSame(['page' => '3', 'with' => 'source,contacts,source_id,catalog_elements,loss_reason,is_price_modified_by_robot'], $leadQuery);
        foreach ([1, 2] as $page) {
            $request = $recorded[$page][0];
            $this->assertSame('GET', $request->method());
            $this->assertStringStartsWith('https://workflow-read.test/api/v4/talks?', $request->url());
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame(['entity_type' => 'lead', 'entity_id' => ['42', '43']], $query['filter']);
            $this->assertSame((string) $page, $query['page']);
        }
    }

    public function test_deal_by_id_keeps_the_card_when_talks_are_unavailable(): void
    {
        $lead = ['id' => 42, '_embedded' => [
            'tags' => [['id' => 1, 'name' => 'Входящие']],
            'contacts' => [['id' => 11, 'is_main' => true]],
            'source' => ['id' => 2, 'name' => 'Сайт'],
        ]];
        Http::preventStrayRequests();
        Http::fake([
            'https://workflow-read.test/api/v4/leads/42?*' => Http::response($lead),
            'https://workflow-read.test/api/v4/talks?*' => Http::sequence()->pushStatus(403)->pushStatus(204),
        ]);

        $config = ['operation' => 'leads.one', 'id' => 42];
        $result = $this->executeDealRead($config);
        $this->assertTrue($result['success']);
        $data = $result['output']['data'];
        $this->assertSame([$data], $result['output']['items']);
        $this->assertSame($lead['_embedded'], $data['_embedded']);
        $this->assertSame('Не удалось получить беседы amoCRM.', $data['talks_error']);

        $data = $this->executeDealRead($config)['output']['data'];
        $this->assertSame([], $data['_embedded']['talks']);
        $this->assertArrayNotHasKey('talks_error', $data);
        Http::assertSentCount(4);
    }

    public function test_no_talks_are_requested_for_empty_results_or_the_trash(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://workflow-read.test/api/v4/leads/404?*' => Http::response(status: 204),
            'https://workflow-read.test/api/v4/leads?with=only_deleted' => Http::response([
                '_embedded' => ['leads' => [['id' => 42, 'is_deleted' => true]]],
            ]),
        ]);

        $this->assertSame([], $this->executeDealRead(['operation' => 'leads.one', 'id' => 404])['output']['items']);
        $deleted = $this->executeDealRead(['operation' => 'leads.list', 'body_mode' => 'json', 'json_body' => '{"with":"only_deleted"}']);
        $this->assertSame([['id' => 42, 'is_deleted' => true]], $deleted['output']['items']);
        Http::assertSentCount(2);
    }

    private function executeDealRead(array $config): array
    {
        $executor = app(WorkflowAmoCrmActionExecutor::class);
        $account = (new Account)->forceFill(['endpoint' => 'https://workflow-read.test', 'access_token' => 'test-only']);

        return (new \ReflectionMethod($executor, 'readAmo'))->invoke($executor, $account, $config);
    }
}
