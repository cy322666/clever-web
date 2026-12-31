<?php

namespace Tests\Unit\Workflows;

use App\Services\Workflows\WorkflowExpressionCatalog;
use App\Services\Workflows\WorkflowOutputView;
use App\Workflows\Context\WorkflowContext;
use Tests\Support\WorkflowCanvasDatabase;
use Tests\TestCase;

class WorkflowExpressionsTest extends TestCase
{
    public function test_amo_data_panel_shows_only_response_body_with_original_resolvable_paths(): void
    {
        $actions=[['id'=>'note','type'=>'amocrm_add_note','name'=>'Примечание','config'=>[]],['id'=>'next','type'=>'workflow_delay','config'=>[]]];
        $output=['entity_id'=>42,'amo_exchange'=>[['request'=>['method'=>'POST','url'=>'https://example.test','body'=>['text'=>'test']], 'response'=>['code'=>200,'body'=>['id'=>42]]]]];
        $sources=WorkflowExpressionCatalog::sources($actions,'next',['step_outputs'=>['note'=>$output]]);
        $this->assertSame(['Результат','id'],array_column($sources[1]['fields'],'label'));
        $context=(new WorkflowContext)->setStepOutput('note',$output)->setVariable('_node_names',['Примечание'=>['note']]);
        $this->assertSame(42,$context->resolve($sources[1]['fields'][1]['expression']));
        $this->assertSame(42,$context->resolve('{{ $node["note"].json.entity_id }}'));
    }
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowCanvasDatabase::prepare();
    }

    public function test_node_references_preserve_types_and_legacy_text_masks(): void
    {
        $context = (new WorkflowContext(['lead' => ['id' => 456]]))->setStepOutput('fetch', ['items' => [['id' => 123]], 'count' => 1, 'empty' => false]);
        $context->setVariable('_node_names', ['Сделки' => ['fetch']]);
        $this->assertSame(123, $context->resolve('{{ $node["fetch"].json.items[0].id }}'));
        $this->assertSame([['id' => 123]], $context->resolve('{{ $("Сделки").item.json.items }}'));
        $this->assertFalse($context->resolve('{{ $json.empty }}'));
        $this->assertSame(456, $context->resolve('{{ $node["trigger"].json.lead.id }}'));
        $this->assertSame('Сделка 123', $context->resolve('Сделка {{ $node["fetch"].json.items[0].id }}'));
        $this->assertSame('456', $context->resolve('{{lead.id}}'));
        $this->assertNull($context->resolve('{{ $node["missing"].json.id }}'));
        $this->assertSame(1, WorkflowContext::fromArray($context->toArray())->resolve('{{ $json.count }}'));
    }

    public function test_short_list_references_keep_public_counters_without_exposing_transport_data(): void
    {
        $output = ['items' => [['id' => 7]], 'count' => 1, 'input_count' => 2, 'has_matches' => true,
            'amo_exchange' => [['request' => ['body' => ['secret' => 'internal']]]]];
        $context = (new WorkflowContext)->setStepOutput('filter', $output)
            ->setVariable('_node_names', ['Фильтр списка' => ['filter']]);

        $this->assertSame(1, $context->resolve('{{ $("Фильтр списка").count }}'));
        $this->assertSame(2, $context->resolve('{{ $("Фильтр списка").input_count }}'));
        $this->assertTrue($context->resolve('{{ $("Фильтр списка").has_matches }}'));
        $this->assertSame([['id' => 7]], $context->resolve('{{ $("Фильтр списка") }}'));
        $this->assertSame(['count' => 1, 'items' => [['id' => 7]]], WorkflowOutputView::input($output));
        $this->assertNull($context->resolve('{{ $("Фильтр списка").amo_exchange }}'));
    }

    public function test_expression_path_defaults_distinguish_null_from_absent_fields(): void
    {
        $context = (new WorkflowContext(['source' => 'amocrm', 'entity' => 'message', 'item' => ['text' => null]]))
            ->setStepOutput('fetch', ['items' => [['text' => null]], 'has_more' => false])
            ->setVariable('_node_names', ['Сообщение' => ['trigger'], 'Список' => ['fetch'], 'Другой запуск' => ['trigger:other']])
            ->setVariable('_workflow_values', ['text' => null]);
        $missing = new \stdClass;
        foreach (['$("Сообщение").text', '$("Список").first().text', '$node["fetch"].json.items[0].text', '$json.items[0].text', '$vars.text'] as $path) {
            $this->assertNull($context->get($path, $missing), $path);
            $this->assertSame($missing, $context->get(str_replace('.text', '.missing', $path), $missing), $path);
            $this->assertNull($context->get(str_replace('.text', '.missing', $path)), $path);
        }
        $this->assertSame($missing, $context->get('$("Не выполнена").text', $missing));
        $this->assertSame($missing, $context->get('$("Другой запуск").text', $missing));
    }

    public function test_open_deal_counters_ignore_closed_statuses_and_flags(): void
    {
        $context = new WorkflowContext([
            'contact' => ['_embedded' => ['leads' => [
                ['id' => 1, 'status_id' => 100],
                ['id' => 2, 'status_id' => 142],
                ['id' => 3, 'is_closed' => true],
            ]]],
            'company' => ['leads' => [
                ['id' => 4],
                ['id' => 5, 'closed_at' => 1],
                ['id' => 6, 'status_id' => 143],
            ]],
        ]);

        $this->assertSame('1', $context->resolve('{{contact.open_leads_count}}'));
        $this->assertSame('1', $context->resolve('{{company.open_leads_count}}'));
    }

    public function test_picker_excludes_future_nodes_and_the_other_condition_branch(): void
    {
        $actions = [['id' => 'before', 'type' => 'amocrm_query_leads'], ['id' => 'if', 'type' => 'control-condition', 'config' => [
            'true_actions' => [['id' => 'yes', 'type' => 'amocrm_add_note']],
            'false_actions' => [['id' => 'no', 'type' => 'amocrm_add_note']],
        ]], ['id' => 'after', 'type' => 'amocrm_add_note']];
        $sources = WorkflowExpressionCatalog::sources($actions, 'no', []);
        $this->assertSame(['trigger', 'before', 'if'], array_column($sources, 'id'));
        $this->assertFalse($sources[1]['available']);
        $this->assertSame(['id', 'name', 'price', 'pipeline_id', 'status_id'], $sources[1]['fields'][0]['item_fields']);
        $this->assertCount(1, $sources[1]['fields']);
    }

    public function test_read_query_does_not_invent_lead_fields_before_execution(): void
    {
        $actions = [['id' => 'contacts', 'type' => 'amocrm_read'], ['id' => 'next', 'type' => 'amocrm_add_note']];
        $sources = WorkflowExpressionCatalog::sources($actions, 'next', []);
        $paths = array_column($sources[1]['fields'], 'path');

        $this->assertNotContains('.data', $paths);
        $this->assertSame(['Весь результат'], $paths);
        $this->assertSame(['id'], $sources[1]['fields'][0]['item_fields']);
        $this->assertFalse($sources[1]['available']);
    }

    public function test_input_tree_keeps_short_labels_and_exact_parent_paths(): void
    {
        $fields = WorkflowExpressionCatalog::sources([], null, ['trigger_data' => ['items' => [['Имя.поле' => 'Тест']], 'count' => 1]])[0]['fields'];
        $this->assertSame(['Результат', 'items', 'count'], array_column($fields, 'label'));
        $this->assertSame('array', $fields[1]['type']);
        $this->assertSame(1, $fields[1]['count']);
        $this->assertSame(['Имя.поле'], $fields[1]['item_fields']);
    }

    public function test_filter_item_suggestions_include_collection_body_keys_without_positions(): void
    {
        $actions = [
            ['id' => 'deals', 'type' => 'amocrm_query_leads', 'name' => 'Получить сделки'],
            ['id' => 'filter', 'type' => 'workflow_filter_list', 'name' => 'Фильтр списка'],
        ];
        $sources = WorkflowExpressionCatalog::sources($actions, 'filter', ['step_outputs' => [
            'deals' => ['items' => [['id' => 1, 'name' => 'Первый', 'tags' => [['id' => 2]], 'contact' => ['name' => 'Иван']]], 'has_more' => false],
        ]]);
        $this->assertSame(['id', 'name', 'tags', 'contact', 'contact.name'], $sources[1]['fields'][0]['item_fields']);
        $this->assertCount(1, $sources[1]['fields']);
        $this->assertStringNotContainsString('[0]', json_encode($sources[1]));
    }

    public function test_picker_does_not_ship_copies_of_full_arrays_but_expressions_still_resolve_them(): void
    {
        $items = array_map(fn ($id) => ['id'=>$id, 'text'=>str_repeat('x', 100)], range(1, 1000));
        $input = ['items'=>$items, 'token'=>'not-for-the-picker'];
        $sources = WorkflowExpressionCatalog::sources([], null, ['trigger_data'=>$input]);
        $picker = WorkflowExpressionCatalog::forPicker($sources);
        $this->assertLessThan(strlen(json_encode($sources)) / 3, strlen(json_encode($picker)));
        $this->assertSame($input, $sources[0]['fields'][0]['value']);
        $this->assertNull($picker[0]['fields'][0]['value']);
        $this->assertSame(1000, $picker[0]['fields'][1]['count']);
        $this->assertFalse($picker[0]['truncated']);
        $this->assertSame(array_column($sources[0]['fields'],'expression'), array_column($picker[0]['fields'],'expression'));
        $this->assertStringNotContainsString('not-for-the-picker', json_encode($picker));
        $context = (new WorkflowContext($input))->setVariable('_node_names', WorkflowExpressionCatalog::nodeNames([]));
        $this->assertSame($items, $context->resolve($picker[0]['fields'][1]['expression']));
        $this->assertSame(['id', 'text'], $picker[0]['fields'][1]['item_fields']);
        $this->assertCount(2, $picker[0]['fields']);
    }

    public function test_named_trigger_and_duplicate_actions_resolve_the_exact_nested_output(): void
    {
        $definition = ['trigger'=>['type'=>'generic-webhook','name'=>'Входящий хук'], 'actions'=>[
            ['id'=>'a','type'=>'amocrm_read','name'=>'Мои "сделки": ответ'],
            ['id'=>'b','type'=>'amocrm_read','name'=>'Мои "сделки": ответ'],
            ['id'=>'c','type'=>'amocrm_add_note'],
        ]];
        $context = (new WorkflowContext(['body'=>['leads'=>[['id'=>42]]]]))
            ->setStepOutput('a',['items'=>[['id'=>1]]])->setStepOutput('b',['items'=>[['id'=>2]]])
            ->setVariable('_node_names',WorkflowExpressionCatalog::nodeNames($definition['actions'],$definition));
        $sources = WorkflowExpressionCatalog::sources($definition['actions'],'c',$context->toArray(),null,$definition);
        $this->assertSame(['Входящий хук','Мои "сделки": ответ','Мои "сделки": ответ (2)'],array_column($sources,'name'));
        $this->assertSame(['id'], $sources[0]['fields'][1]['item_fields']);
        $this->assertSame(['id'], $sources[1]['fields'][1]['item_fields']);
        $this->assertSame(['id'], $sources[2]['fields'][1]['item_fields']);
        $this->assertSame([['id' => 1]], $context->resolve($sources[1]['fields'][1]['expression']));
        $this->assertSame(1,$context->resolve('{{ $node["a"].json.items[0].id }}'));
    }

    public function test_renaming_updates_generated_references_without_touching_ids_or_code(): void
    {
        $before = ['a'=>'Сделки','b'=>'Сделки (2)'];
        $after = ['a'=>'Продажи','b'=>'Сделки'];
        $config = ['text'=>'{{ $node["Сделки"].json.id }} / {{ $node["Сделки (2)"].json.id }} / {{ $node["a"].json.id }}', 'javascript_code'=>'return "{{ $node[\"Сделки\"].json }}";'];
        $result = WorkflowExpressionCatalog::remapReferences($config,$before,$after);
        $this->assertSame('{{ $node["Продажи"].json.id }} / {{ $node["Сделки"].json.id }} / {{ $node["a"].json.id }}',$result['text']);
        $this->assertSame($config['javascript_code'],$result['javascript_code']);
    }

    public function test_additional_start_alias_does_not_read_another_start_payload(): void
    {
        $definition = ['trigger'=>['type'=>'manual'], 'additional_triggers'=>[['id'=>'trigger:hook','type'=>'generic-webhook','config'=>[],'name'=>'Хук']]];
        $context = (new WorkflowContext(['_workflow_start_node_id'=>'trigger:hook','body'=>['id'=>42]]))
            ->setVariable('_node_names',WorkflowExpressionCatalog::nodeNames([],$definition));
        $this->assertSame(42,$context->resolve('{{ $node["Хук"].json.body.id }}'));
        $this->assertNull($context->resolve('{{ $node["trigger:other"].json.body.id }}'));
    }

    public function test_reordering_same_name_nodes_preserves_the_referenced_node(): void
    {
        $actions = [
            ['id'=>'a','type'=>'amocrm_read','name'=>'Сделки','config'=>[]],
            ['id'=>'b','type'=>'amocrm_read','name'=>'Сделки','config'=>[]],
            ['id'=>'c','type'=>'amocrm_add_note','config'=>['text'=>'{{ $node["Сделки"].json.id }}']],
        ];
        $page = \Livewire\Livewire::test(\Tests\Support\WorkflowCanvasFixture::class)
            ->set('workflowActions',$actions)
            ->set('definition',['trigger'=>['type'=>'manual','config'=>[]],'actions'=>$actions])
            ->call('reorderWorkflowActions','',0,1);
        $this->assertSame('{{ $node["Сделки (2)"].json.id }}',$page->get('workflowActions')[2]['config']['text']);
        $context = (new WorkflowContext)->setStepOutput('a',['id'=>42])->setStepOutput('b',['id'=>99])
            ->setVariable('_node_names',WorkflowExpressionCatalog::nodeNames($page->get('workflowActions')));
        $this->assertSame(42,$context->resolve($page->get('workflowActions')[2]['config']['text']));
    }

    public function test_webhook_picker_shows_only_body_without_changing_expression_paths_or_runtime_data(): void
    {
        $body = ['leads'=>['status'=>[['id'=>42]]]];
        $input = ['body'=>$body,'payload'=>$body,'headers'=>['host'=>'test'],'query'=>[], 'method'=>'POST','received_at'=>'today'];
        $definition = ['trigger'=>['type'=>'generic-webhook','name'=>'Вебхук']];
        $source = WorkflowExpressionCatalog::sources([],null,['trigger_data'=>$input],null,$definition)[0];
        $this->assertSame('',$source['fields'][0]['key']);
        $this->assertSame(['Результат','leads','status'],array_column($source['fields'],'label'));
        $context = (new WorkflowContext($input))->setVariable('_node_names',WorkflowExpressionCatalog::nodeNames([],$definition));
        $this->assertSame(['id'], $source['fields'][2]['item_fields']);
        $this->assertSame($input,$context->getTriggerData());
        $this->assertSame($body,$context->resolve($source['fields'][0]['expression']));
    }

    public function test_picker_keys_with_dots_quotes_and_brackets_resolve_literally(): void
    {
        $input = ['meta' => ['user' => ['id' => 900], 'user.id' => 12, 'id"поля' => false, 'x[0]' => 0, 'x:y' => 34, 'x/y' => 'url']];
        $source = WorkflowExpressionCatalog::sources([], null, ['trigger_data' => $input])[0];
        $context = (new WorkflowContext($input))->setVariable('_node_names', WorkflowExpressionCatalog::nodeNames([]));
        foreach ($source['fields'] as $field) {
            $this->assertSame($field['value'], $context->resolve($field['expression']), $field['expression']);
        }
        $context->setStepOutput('values', [$input])->setVariable('_workflow_values', $input);
        $this->assertSame(12, $context->resolve('{{ $json[0].meta["user.id"] }}'));
        $this->assertSame(12, $context->resolve("{{ \$vars.meta['user.id'] }}"));
        $this->assertSame(900, $context->resolve('{{ $json[0].meta.user.id }}'));
    }

    public function test_modifiers_do_not_depend_on_having_surrounding_text(): void
    {
        $context = (new WorkflowContext(['price' => 0]))
            ->setStepOutput('lead', ['name' => '  Тест  ', 'price' => 0, 'date' => '2026-12-25 10:00:00', 'tags' => ['vip', 'new']])
            ->setVariable('_node_names', ['amoCRM: Сделка' => ['lead']]);
        foreach ([
            '$("amoCRM: Сделка").name:trim:upper' => 'ТЕСТ',
            '$("amoCRM: Сделка").date:sub(1 day):date(d.m.Y)' => '24.12.2026',
            '$json.tags:join(, )' => 'vip, new',
            '$json.price:json' => '0',
            '$json.missing:default(Резерв)' => 'Резерв',
        ] as $path => $expected) {
            $this->assertSame($expected, $context->resolve('{{ '.$path.' }}'), $path);
            $this->assertSame('Поле '.$expected, $context->resolve('Поле {{ '.$path.' }}'), $path);
        }
        $this->assertSame('0', $context->resolve('{{price:json}}'));
        $this->assertSame(0, $context->resolve('{{ $json.price:default(100) }}'));
    }
}
