<?php

namespace Tests\Unit\Workflows;

use App\Services\Workflows\WorkflowExpressionCatalog;
use App\Services\Workflows\WorkflowOutputView;
use App\Services\Workflows\WorkflowTriggerReferenceCatalog;
use App\Workflows\Context\WorkflowContext;
use App\Workflows\Triggers\AmoCrmWebhookTriggerCatalog;
use Tests\TestCase;

class WorkflowTriggerReferenceCatalogTest extends TestCase
{
    public function test_manual_widget_starts_offer_the_user_before_a_run_and_resolve_it_as_a_responsible_user_id(): void
    {
        foreach (['amo-bulk' => 'Массовое действие', 'amo-button' => 'Кнопка'] as $type => $name) {
            $definition = ['trigger' => ['type' => $type, 'name' => $name], 'actions' => []];
            $source = WorkflowExpressionCatalog::sources([], null, [], null, $definition)[0];
            $fields = collect($source['fields'])->keyBy('path');
            $expression = '{{ $('.json_encode($name, JSON_UNESCAPED_UNICODE).').user.id }}';

            $this->assertFalse($source['available']);
            $this->assertSame($expression, $fields['.user.id']['expression']);
            $this->assertNull($fields['.user.id']['value']);
            $this->assertArrayNotHasKey('.initiator.id', $fields);
            $this->assertSame('Кто запустил', WorkflowTriggerReferenceCatalog::maskGroups($definition)['Событие: '.$name][$expression]);

            $context = (new WorkflowContext([
                '_workflow_start_node_id' => 'trigger', 'source' => 'amocrm-list-bulk', 'entity' => 'contact',
                'user' => ['id' => 42], 'item' => ['id' => 81, 'user' => ['id' => 42]],
            ]))->setVariable('_node_names', WorkflowExpressionCatalog::nodeNames([], $definition));
            $this->assertSame(['responsible_user_id' => 42], $context->resolve(['responsible_user_id' => $expression]));
        }

        $this->assertArrayNotHasKey('user.id', WorkflowTriggerReferenceCatalog::fields('digital-pipeline'));
    }

    public function test_customer_pipeline_has_its_own_reference_and_preserves_existing_lead_expressions(): void
    {
        $definition = [
            'trigger' => ['type' => 'digital-pipeline', 'name' => 'Digital Pipeline'],
            'additional_triggers' => [[
                'id' => 'trigger:customer', 'type' => 'digital-pipeline-customer', 'name' => 'Digital Pipeline: покупатели',
            ]],
            'actions' => [],
        ];
        $references = WorkflowTriggerReferenceCatalog::editorReferences();
        $this->assertSame(['id' => null, 'name' => null], $references['digital-pipeline']['body']);
        $this->assertSame(['id' => null, 'name' => null, 'entity' => null, 'status_id' => null], $references['digital-pipeline-customer']['body']);

        $input = ['_workflow_start_node_id' => 'trigger:customer', 'source' => 'amocrm-digital-pipeline', 'entity' => 'customer'];
        $source = WorkflowExpressionCatalog::sources([], null, ['trigger_data' => $input], null, $definition)[0];
        $fields = collect($source['fields'])->keyBy('path');
        $this->assertFalse($source['available']);
        $this->assertSame('{{ $("Digital Pipeline: покупатели").status_id }}', $fields['.status_id']['expression']);
        $this->assertNull($fields['.status_id']['value']);

        $input['item'] = ['id' => 81, 'name' => 'Покупатель', 'entity' => 'customer', 'status_id' => 42];
        $context = (new WorkflowContext($input))->setVariable('_node_names', WorkflowExpressionCatalog::nodeNames([], $definition));
        $this->assertSame(81, $context->resolve($fields['.id']['expression']));
        $this->assertSame(42, $context->resolve($fields['.status_id']['expression']));
        $this->assertSame('customer', $context->resolve($fields['.entity']['expression']));
        $this->assertNull($context->resolve('{{ $("Digital Pipeline").id }}'));
    }

    public function test_widget_launch_user_supports_saved_expressions_and_historical_runs_without_duplicate_fields(): void
    {
        foreach (['amocrm-list-bulk' => ['amo-bulk', 'Массовое действие'], 'amocrm-button' => ['amo-button', 'Кнопка']] as $source => [$type, $name]) {
            $definition = ['trigger' => ['type' => $type, 'name' => $name], 'actions' => []];
            foreach (['user', 'initiator'] as $storedKey) {
                $trigger = [
                    '_workflow_start_node_id' => 'trigger', 'source' => $source, 'entity' => 'contact',
                    $storedKey => ['id' => 42], 'item' => ['id' => 81, $storedKey => ['id' => 42]],
                ];
                $context = (new WorkflowContext($trigger))
                    ->setVariable('_node_names', WorkflowExpressionCatalog::nodeNames([], $definition));

                foreach (['user', 'initiator'] as $expressionKey) {
                    $expression = '{{ $('.json_encode($name, JSON_UNESCAPED_UNICODE).').'.$expressionKey.'.id }}';
                    $this->assertSame(['responsible_user_id' => 42], $context->resolve(['responsible_user_id' => $expression]));
                }
                $this->assertSame(['id' => 81, 'user' => ['id' => 42]], WorkflowOutputView::trigger($trigger));
                $this->assertSame($trigger, $context->getTriggerData());

                $fields = collect(WorkflowExpressionCatalog::sources([], null, ['trigger_data' => $trigger], null, $definition)[0]['fields'])->keyBy('path');
                $this->assertSame(42, $fields['.user.id']['value']);
                $this->assertArrayNotHasKey('.initiator.id', $fields);
            }
        }
    }

    public function test_editor_reference_matches_canonical_webhook_body_without_sample_values(): void
    {
        $references = WorkflowTriggerReferenceCatalog::editorReferences();
        foreach (AmoCrmWebhookTriggerCatalog::classes() as $class) {
            [$entity, $action] = $class::payloadItemPath();
            $reference = $references[$class::type()];
            $this->assertStringNotContainsString('amoCRM:', $reference['label']);
            $this->assertSame([$reference['shape']], $reference['body'][$entity][$action]);
            array_walk_recursive($reference['body'], fn ($value) => $this->assertNull($value));
        }

        $this->assertSame('Сменился статус', $references['amocrm-status-lead']['label']);
        $this->assertSame('WhatsApp-шаблон на одобрении', $references['amocrm-add-chat-template-review']['label']);
        $this->assertArrayHasKey('old_status_id', $references['amocrm-status-lead']['body']['leads']['status'][0]);
        $this->assertArrayNotHasKey('old_status_id', $references['amocrm-add-lead']['body']['leads']['add'][0]);
        $this->assertSame([['value' => null]], $references['amocrm-add-lead']['shape']['custom_fields'][0]['values']);
        $this->assertArrayNotHasKey('generic-webhook', $references);
    }

    public function test_short_event_labels_do_not_break_implicit_node_references_in_saved_formulas(): void
    {
        $definition = ['trigger' => ['type' => 'amocrm-status-lead'], 'actions' => []];
        $context = (new WorkflowContext(['source' => 'amocrm', 'entity' => 'lead', 'item' => ['id' => 81]]))
            ->setVariable('_node_names', WorkflowExpressionCatalog::nodeNames([], $definition));
        $this->assertSame(81, $context->resolve('{{ $("amoCRM: сменился статус").id }}'));
    }

    public function test_every_amo_event_has_a_business_field_reference_without_a_recorded_run(): void
    {
        foreach (AmoCrmWebhookTriggerCatalog::eventCodes() as $event) {
            $type = 'amocrm-'.str_replace('_', '-', $event);
            $this->assertNotEmpty(WorkflowTriggerReferenceCatalog::fields($type), $type);
        }

        $definition = ['trigger' => ['type' => 'amocrm-add-message', 'name' => 'amoCRM: входящее сообщение'], 'actions' => []];
        $source = WorkflowExpressionCatalog::sources([], null, ['trigger_data' => ['_workflow_start_node_id' => 'trigger']], null, $definition)[0];
        $fields = collect($source['fields'])->keyBy('path');

        $this->assertFalse($source['available']);
        $this->assertSame('{{ $("amoCRM: входящее сообщение").entity_id }}', $fields['.entity_id']['expression']);
        $this->assertSame('{{ $("amoCRM: входящее сообщение").author.name }}', $fields['.author.name']['expression']);
        $this->assertNull($fields['.entity_id']['value']);
        $this->assertArrayNotHasKey('.payload', $fields);
        $this->assertArrayNotHasKey('.account', $fields);

        $groups = WorkflowTriggerReferenceCatalog::maskGroups($definition);
        $this->assertSame('ID сущности, если передан', $groups['Событие: amoCRM: входящее сообщение'][$fields['.entity_id']['expression']]);
        $html = view('filament.workflow-builder.mask-reference', ['groups' => $groups, 'systemIdGroups' => []])->render();
        $this->assertStringContainsString('entity_id', $html);

        $context = (new WorkflowContext(['_workflow_start_node_id' => 'trigger', 'entity' => 'message',
            'item' => ['id' => 'message-1', 'entity_id' => 91, 'text' => 'Привет'],
        ]))->setVariable('_node_names', WorkflowExpressionCatalog::nodeNames([], $definition));
        $this->assertSame(91, $context->resolve($fields['.entity_id']['expression']));
    }

    public function test_reference_is_specific_to_each_trigger_and_does_not_invent_a_webhook_body(): void
    {
        $definition = ['trigger' => ['type' => 'amocrm-status-lead', 'name' => 'Этап сделки'],
            'additional_triggers' => [['id' => 'trigger:message', 'type' => 'amocrm-add-message', 'name' => 'Сообщение', 'config' => []]],
            'actions' => []];
        $groups = WorkflowTriggerReferenceCatalog::maskGroups($definition);

        $this->assertArrayHasKey('{{ $("Этап сделки").old_status_id }}', $groups['Событие: Этап сделки']);
        $this->assertArrayHasKey('{{ $("Сообщение").entity_id }}', $groups['Событие: Сообщение']);
        $this->assertArrayNotHasKey('{{ $("Сообщение").old_status_id }}', $groups['Событие: Сообщение']);
        $this->assertSame([], WorkflowTriggerReferenceCatalog::fields('generic-webhook'));
        $this->assertSame([], WorkflowTriggerReferenceCatalog::fields('manual'));
    }

    public function test_real_event_keeps_its_reference_fields_when_one_delivery_omits_them(): void
    {
        $definition = ['trigger' => ['type' => 'amocrm-add-message', 'name' => 'Входящее сообщение'], 'actions' => []];
        $item = ['id' => 'message-1', 'text' => 'Привет', 'author' => ['id' => 'person-1']];
        $source = WorkflowExpressionCatalog::sources([], null, ['trigger_data' => [
            '_workflow_start_node_id' => 'trigger', 'source' => 'amocrm', 'entity' => 'message', 'item' => $item,
        ]], null, $definition)[0];
        $fields = collect($source['fields'])->keyBy('key');

        $this->assertTrue($source['available']);
        $this->assertSame($item, $fields['']['value']);
        $this->assertSame('Привет', $fields['.text']['value']);
        $this->assertTrue($fields['.text']['available']);
        $this->assertSame('{{ $("Входящее сообщение").element_id }}', $fields['.element_id']['expression']);
        $this->assertFalse($fields['.element_id']['available']);
        $this->assertNull($fields['.element_id']['value']);
        $this->assertFalse($fields['.author.name']['available']);
        $this->assertSame('person-1', $fields['.author.id']['value']);

        $withoutAuthor = WorkflowExpressionCatalog::sources([], null, ['trigger_data' => [
            'source' => 'amocrm', 'entity' => 'message', 'item' => ['id' => 'message-2', 'author' => null],
        ]], null, $definition)[0];
        $nestedFields = collect($withoutAuthor['fields'])->keyBy('key');
        $this->assertArrayHasKey('.author.name', $nestedFields);
        $this->assertFalse($nestedFields['.author.name']['available']);
    }

    public function test_message_variants_offer_their_own_documented_fields(): void
    {
        $incoming = WorkflowTriggerReferenceCatalog::fields('amocrm-add-message');
        $outgoing = WorkflowTriggerReferenceCatalog::fields('amocrm-add-outgoing-message');

        $this->assertArrayHasKey('element_id', $incoming);
        $this->assertArrayHasKey('message_type', $incoming);
        $this->assertArrayNotHasKey('recipient.id', $incoming);
        $this->assertArrayHasKey('recipient.id', $outgoing);
        $this->assertArrayHasKey('author.user_id', $outgoing);
        $this->assertArrayHasKey('result.text', WorkflowTriggerReferenceCatalog::fields('amocrm-update-task'));
    }

    public function test_outgoing_message_and_template_review_show_only_the_entity_body(): void
    {
        foreach (['outgoing_message', 'chat_template_review'] as $entity) {
            $item = ['id' => 42, 'entity_id' => 91];
            $this->assertSame($item, WorkflowOutputView::trigger([
                'source' => 'amocrm', 'entity' => $entity, 'item' => $item,
                'payload' => ['account' => ['id' => 1], $entity => ['add' => [$item]]],
            ]));
        }
    }
}
