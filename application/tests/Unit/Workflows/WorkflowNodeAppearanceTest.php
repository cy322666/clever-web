<?php

namespace Tests\Unit\Workflows;

use App\Services\Workflows\WorkflowNodeAppearance;
use BladeUI\Icons\Factory;
use Illuminate\Support\Facades\Blade;
use Leek\FilamentWorkflows\Actions\ActionRegistry;
use Leek\FilamentWorkflows\Triggers\TriggerRegistry;
use Tests\TestCase;

class WorkflowNodeAppearanceTest extends TestCase
{
    public function test_node_icons_use_the_existing_svg_set_without_image_tiles(): void
    {
        foreach (['amocrm_create_contact', 'amocrm_update_contact_fields', 'amocrm_create_lead', 'workflow_loop', 'workflow_set_variable', 'http_request', 'telegram_send_message'] as $type) {
            $html = Blade::render('<x-workflow-node-icon :appearance="$appearance"/>', ['appearance' => WorkflowNodeAppearance::action($type)]);
            $this->assertStringContainsString('<svg', $html);
            $this->assertStringContainsString('currentColor', $html);
            $this->assertStringContainsString('workflow-node-glyph--minimal', $html);
            $this->assertStringNotContainsString('data-node-artwork=', $html);
            $this->assertStringNotContainsString('workflowNodeArtwork', $html);
        }
    }

    public function test_node_icons_are_inline_and_need_no_image_or_sprite_request(): void
    {
        $appearances = [WorkflowNodeAppearance::trigger('manual')];
        foreach (['amocrm_find_entity', 'amocrm_create_contact', 'amocrm_update_contact_fields', 'workflow_loop', 'workflow_set_variable', 'http_request', 'telegram_send_message'] as $type) {
            $appearances[] = WorkflowNodeAppearance::action($type);
        }
        foreach ($appearances as $appearance) {
            $html = Blade::render('<x-workflow-node-icon :appearance="$appearance"/>', compact('appearance'));
            $document = new \DOMDocument;
            @$document->loadHTML($html);
            $this->assertGreaterThan(0, $document->getElementsByTagName('path')->length);
            $this->assertDoesNotMatchRegularExpression('/<(?:use|image|mask|filter|linearGradient|radialGradient)\b|(?:href|fill-opacity)=/i', $html);
            $this->assertStringContainsString('currentColor', $html);
        }
    }

    public function test_condition_keeps_its_existing_branch_glyph_without_a_background_tile(): void
    {
        foreach (['condition', 'control-condition'] as $type) {
            $html = Blade::render('<x-workflow-node-icon :appearance="$appearance"/>', ['appearance' => WorkflowNodeAppearance::action($type)]);
            $this->assertStringContainsString('<svg', $html);
            $this->assertStringContainsString('workflow-node-glyph__main', $html);
            $this->assertStringNotContainsString('data-node-artwork=', $html);
            $this->assertStringNotContainsString('workflowNodeArtwork', $html);
        }
    }

    public function test_switch_in_history_renders_named_ports_in_rule_order_with_escaped_labels(): void
    {
        $html = Blade::render('<x-filament-workflows::workflows.action-card :action="$action" :read-only="true"/>', [
            'action' => ['id' => 'sw', 'type' => 'workflow_switch', 'name' => 'Switch', 'config' => [
                'conditions' => [['id' => 'case_z', 'label' => '<Заказ>'], ['id' => 'case_b']],
            ]],
        ]);
        preg_match_all('/data-switch-port="([^"]+)"/', $html, $ports);
        $this->assertSame(['case_z', 'case_b', 'fallback'], $ports[1]);
        $this->assertStringContainsString('&lt;Заказ&gt;', $html);
        $this->assertStringContainsString('Ветка 2', $html);
        $this->assertStringContainsString('Иначе', $html);
        $this->assertStringNotContainsString('<Заказ>', $html);
    }

    public function test_javascript_node_shows_its_language_instead_of_a_generic_code_symbol(): void
    {
        foreach ([false, true] as $disabled) {
            $html = Blade::render('<x-filament-workflows::workflows.action-card :action="$action" :read-only="true"/>', [
                'action'=>['id'=>'code','type'=>'workflow_javascript','name'=>'Преобразовать данные','disabled'=>$disabled],
            ]);
            $this->assertStringContainsString('data-node-family="data"', $html);
            $this->assertStringContainsString('data-node-language="javascript" aria-hidden="true">JS</span>', $html);
            $this->assertStringNotContainsString('data-node-artwork="javascript"', $html);
            $this->assertStringNotContainsString('wficon-code', $html);
        }
    }

    public function test_crm_operations_keep_the_entity_and_operation_color_metadata(): void
    {
        foreach (['contact' => 'user', 'lead' => 'briefcase', 'company' => 'buildings'] as $entity => $glyph) {
            foreach (['amocrm_find_entity' => 'magnifying-glass', 'amocrm_create_'.$entity => 'plus', 'amocrm_update_'.$entity.'_fields' => 'pencil-simple'] as $type => $modifier) {
                $tone = ['magnifying-glass'=>'query', 'plus'=>'create', 'pencil-simple'=>'update'][$modifier];
                $this->assertSame(['family'=>'crm', 'glyph'=>$glyph, 'modifier'=>$modifier, 'tone'=>$tone], WorkflowNodeAppearance::action($type, ['target_entity'=>$entity]));
            }
        }
        $this->assertSame('note', WorkflowNodeAppearance::action('amocrm_add_note', ['target_entity'=>'lead'])['glyph']);
        $this->assertSame('tag', WorkflowNodeAppearance::action('amocrm_read', ['operation'=>'contacts.tags'])['glyph']);
        $this->assertSame('briefcase', WorkflowNodeAppearance::action('amocrm_read', ['operation'=>'leads.list'])['glyph']);
    }

    public function test_families_are_semantic_and_not_execution_statuses(): void
    {
        foreach (['control-condition'=>'control', 'workflow_loop'=>'control', 'workflow_filter_list'=>'control', 'workflow_delay'=>'control', 'workflow_set_variable'=>'data', 'workflow_javascript'=>'data', 'http_request'=>'http', 'telegram_send_message'=>'telegram', 'unknown'=>'neutral'] as $type=>$family) {
            $this->assertSame($family, WorkflowNodeAppearance::action($type)['family']);
        }
        foreach (['manual'=>'play', 'schedule'=>'clock', 'generic-webhook'=>'webhooks-logo'] as $type=>$glyph) {
            $this->assertSame(['family'=>'trigger','glyph'=>$glyph,'modifier'=>null,'tone'=>'trigger'], WorkflowNodeAppearance::trigger($type));
        }
    }

    public function test_all_start_methods_share_one_color_without_replacing_their_icons(): void
    {
        $types = array_column(app(TriggerRegistry::class)->getAllWithMetadata(), 'type');
        $this->assertContains('manual', $types);
        $this->assertContains('schedule', $types);
        $this->assertContains('generic-webhook', $types);
        foreach ([...$types, 'future-trigger'] as $type) {
            $this->assertSame('trigger', WorkflowNodeAppearance::trigger($type)['tone']);
            foreach ([false, true] as $readOnly) {
                $html = Blade::render('<x-filament-workflows::workflows.trigger-card :type="$type" :read-only="$readOnly"/>', compact('type', 'readOnly'));
                $this->assertStringContainsString('data-node-tone="trigger"', $html, $type);
            }
        }
    }

    public function test_all_registered_nodes_render_local_library_assets(): void
    {
        $appearances = [];
        foreach (app(ActionRegistry::class)->getAllWithMetadata() as $meta) {
            $appearances[] = WorkflowNodeAppearance::action($meta['type'], [], $meta['icon'] ?? '');
        }
        foreach (app(TriggerRegistry::class)->getAllWithMetadata() as $meta) {
            $appearances[] = WorkflowNodeAppearance::trigger($meta['type'], $meta['icon'] ?? '');
        }
        $this->assertGreaterThan(30, count($appearances));
        foreach ($appearances as $appearance) {
            $this->assertStringContainsString('[data-node-tone="'.$appearance['tone'].'"]', file_get_contents(resource_path('css/filament-workflows.css')));
            $html = Blade::render('<x-workflow-node-icon :appearance="$appearance"/>', compact('appearance'));
            $this->assertTrue(str_contains($html, '<svg') || str_contains($html, 'data-node-artwork=') || str_contains($html, 'data-node-language="javascript"'));
            $this->assertStringContainsString('aria-hidden="true"', $html);
            $this->assertStringNotContainsString('<script', $html);
            if (!str_contains($html, 'data-node-artwork=') && !str_contains($html, 'data-node-approved=') && !str_contains($html, 'data-node-language=')) {
                $document = new \DOMDocument;
                @$document->loadHTML($html);
                $this->assertSame(1, $document->getElementsByTagName('svg')->length);
                $this->assertStringContainsString('workflow-node-glyph__main', $html);
                $this->assertStringNotContainsString('workflow-node-glyph__action', $html);
                $this->assertStringNotContainsString('workflow-node-glyph__entity', $html);
            }
        }
    }

    public function test_node_colors_use_the_brandbook_palette_in_editor_and_history(): void
    {
        $types = ['amocrm_find_entity'=>'query', 'amocrm_create_contact'=>'create', 'amocrm_update_contact_fields'=>'update', 'amocrm_link_entity'=>'link',
            'control-condition'=>'condition', 'workflow_loop'=>'loop', 'workflow_filter_list'=>'filter', 'workflow_delay'=>'delay',
            'workflow_set_variable'=>'variable', 'workflow_javascript'=>'javascript', 'http_request'=>'http', 'telegram_send_message'=>'telegram'];
        $css = file_get_contents(resource_path('css/filament-workflows.css'));
        $colors = [];
        foreach ($types as $type => $tone) {
            $this->assertSame($tone, WorkflowNodeAppearance::action($type)['tone']);
            preg_match('/^[^\n]*\[data-node-tone="'.$tone.'"\][^\n{]*\{ --workflow-node-ink: (#[a-f0-9]+);/m', $css, $matches);
            $this->assertNotEmpty($matches, $type);
            $colors[$tone] = $matches[1];
            foreach ([false, true] as $readOnly) {
                $html = Blade::render('<x-filament-workflows::workflows.action-card :action="$action" :read-only="$readOnly"/>', [
                    'action'=>['id'=>'probe', 'type'=>$type, 'name'=>'Одно название', 'disabled'=>true], 'readOnly'=>$readOnly,
                ]);
                $this->assertStringContainsString('data-node-tone="'.$tone.'"', $html);
            }
        }
        $this->assertSame('#4f4f4f', $colors['query']);
        $this->assertSame($colors['query'], $colors['create']);
        $this->assertSame($colors['query'], $colors['update']);
        $this->assertSame($colors['query'], $colors['link']);
        foreach ($colors as $color) {
            $this->assertContains($color, ['#262626', '#4f4f4f', '#ff4e36']);
        }
        $this->assertSame('#ff4e36', $colors['condition']);
        $this->assertSame('#ff4e36', $colors['loop']);
        $this->assertStringContainsString('background: var(--workflow-dark-surface) !important;', $css);
        $this->assertStringContainsString('color: var(--workflow-node-ink) !important;', $css);
        $this->assertStringContainsString('color: var(--workflow-node-bright) !important;', $css);
        $this->assertStringNotContainsString('background: var(--workflow-node-ink)', $css);
    }

    public function test_readonly_cards_share_the_appearance_without_changing_ports(): void
    {
        foreach (['control-condition'=>['yes','no'], 'workflow_loop'=>['done','each'], 'amocrm_create_contact'=>['output']] as $type=>$ports) {
            $html = Blade::render('<x-filament-workflows::workflows.action-card :action="$action" :read-only="true" :execution-count="2"/>', ['action'=>['id'=>'probe','type'=>$type,'name'=>'Проверка','disabled'=>true]]);
            $this->assertStringContainsString('data-node-family=', $html);
            $this->assertStringContainsString('workflow-node-card--disabled', $html);
            $this->assertStringContainsString('workflow-node-status--success', $html);
            $this->assertStringContainsString('workflow-node-status--error', $html);
            $this->assertStringContainsString('workflow-node-port--input', $html);
            foreach ($ports as $port) $this->assertStringContainsString('workflow-node-port--output'.($port === 'output' ? '"' : '-'.$port), $html);
        }
        $trigger = Blade::render('<x-filament-workflows::workflows.trigger-card type="manual" :read-only="true"/>');
        $this->assertStringContainsString('data-node-family="trigger"', $trigger);
        $this->assertStringContainsString('workflow-node-port--output', $trigger);
    }

    public function test_vendored_icons_are_valid_self_contained_current_color_svgs(): void
    {
        foreach (glob(resource_path('svg/workflow-nodes/*.svg')) as $path) {
            $name = pathinfo($path, PATHINFO_FILENAME);
            $svg = app(Factory::class)->svg('wficon-'.$name)->toHtml();
            $this->assertNotFalse(simplexml_load_string($svg), $name);
            $this->assertStringContainsString('viewBox="0 0 256 256"', $svg, $name);
            $this->assertStringContainsString('currentColor', $svg, $name);
            $this->assertDoesNotMatchRegularExpression('/<(script|image|foreignObject)|(?:href|onload|onclick)=/i', $svg, $name);
        }
        $this->assertStringContainsString('MIT', file_get_contents(resource_path('svg/workflow-nodes/LICENSE')));
    }
}
