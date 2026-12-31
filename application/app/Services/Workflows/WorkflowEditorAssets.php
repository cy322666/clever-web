<?php

namespace App\Services\Workflows;

use App\Filament\WorkflowBuilder\Resources\WorkflowResource;
use App\Workflows\Actions\WorkflowAmoCrmActionCatalog;
use App\Workflows\Triggers\ScheduleTrigger;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Str;
use Leek\FilamentWorkflows\Actions\ActionRegistry;
use Leek\FilamentWorkflows\Triggers\TriggerRegistry;
use Livewire\Component;

/** Only data common to this account's editors. Never include a record, draft or webhook. */
final class WorkflowEditorAssets
{
    public static function scope(): ?string
    {
        if (!auth()->check() || WorkflowAdminAccess::isRoot() || !WorkflowResource::canCreate()) {
            return null;
        }

        $connections = WorkflowConnectionAccess::accounts()
            ->where('user_id', auth()->id())->where('active', true)
            ->orderBy('id')->pluck('subdomain', 'id');

        return hash_hmac('sha256', json_encode([
            auth()->id(), session()->getId(), app()->getLocale(),
            $connections, session('workflow.editor.revision'),
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public static function url(): ?string
    {
        $scope = self::scope();

        return $scope === null ? null : route('filament.app.workflows.editor-assets', ['scope' => $scope]);
    }

    public static function invalidate(): void
    {
        session()->put('workflow.editor.revision', Str::uuid()->toString());
    }

    public static function includesAction(string $type): bool
    {
        return !in_array($type, [...WorkflowAmoCrmActionCatalog::unsupportedWorkflowTypes(), 'run_workflow', 'workflow_filter_list'], true);
    }

    public static function catalog(): array
    {
        $actions = [];
        $registry = app(ActionRegistry::class);
        foreach ($registry->getAllWithMetadata() as $item) {
            if (!($item['available'] ?? true) || !self::includesAction($item['type'])) continue;
            $actions[$item['type']] = $item + [
                'defaults' => $registry->getDefaultConfig($item['type']),
                'catalog_visible' => WorkflowNodeCatalog::includesAction($item['type']),
            ];
        }
        $triggers = [];
        $registry = app(TriggerRegistry::class);
        foreach ($registry->getAllWithMetadata() as $item) {
            if (in_array($item['type'], ['date-condition', 'workflow-completed'], true)) continue;
            $item['name'] = WorkflowNodeCatalog::triggerLabel($item['name']);
            $triggers[$item['type']] = $item + [
                'defaults' => $registry->getDefaultConfig($item['type']),
                'catalog_visible' => WorkflowNodeCatalog::includesTrigger($item['type']),
            ];
        }

        return [
            'actions' => $actions,
            'triggers' => $triggers,
            'operations' => WorkflowAmoReadCatalog::availableOperations(),
        ];
    }

    public static function inspector(Component $page, array $catalog): array
    {
        $registry = app(ActionRegistry::class);
        $compiler = app(WorkflowInspectorSchema::class);
        $schemas = [];
        foreach ($catalog['actions'] as $type => $item) {
            // Only an actual SalesBot selection should contact amoCRM.
            if ($type === 'amocrm_start_salesbot') continue;
            $schemas['action:'.$type] = $compiler->describe($page, $registry->getConfigSchema($type), $item['defaults']);
        }
        $schemas['trigger:schedule'] = $compiler->describe($page, ScheduleTrigger::configSchema(), ScheduleTrigger::defaultConfig());
        $triggerReferences = WorkflowTriggerReferenceCatalog::editorReferences();
        foreach ($triggerReferences as $type => $reference) $schemas['trigger:'.$type] ??= [];

        $with = [];
        foreach (WorkflowAmoReadCatalog::operations() as $key => $operation) {
            $with[$key] = WorkflowAmoReadCatalog::withOptions($key);
        }
        $conditionFields = auth()->id() ? WorkflowEditorReferenceQuery::for(\App\Models\amoCRM\Field::class)
            ->where('user_id', auth()->id())->where('active', true)->get()
            ->map(fn ($field) => ['id' => $field->field_id, 'entity' => $field->entity_type, 'type' => $field->type, 'enums' => $field->enums])
            ->all() : [];

        return [
            'schemas' => $schemas,
            'triggerReferences' => $triggerReferences,
            'customFields' => WorkflowExpressionCatalog::customFieldSuggestions(),
            'conditionFields' => $conditionFields,
            'conditionDictionaries' => \App\Workflows\Actions\WorkflowTriggerConditionVariableCatalog::conditionDictionaries(),
            'queryOperations' => ['leads.list', 'contacts.list', 'companies.list', 'customers.list', 'tasks.list'],
            'withOptions' => $with,
            'timezone' => config('app.timezone'),
            'selectUrl' => FilamentAsset::getAlpineComponentSrc('select', 'filament/forms'),
            'codeEditorUrl' => FilamentAsset::getAlpineComponentSrc('code-editor', 'filament/forms'),
        ];
    }
}
