<?php

namespace App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages\Concerns;

use App\Support\ErrorMessage;
use App\Services\Workflows\WorkflowGraph;
use Filament\Notifications\Notification;
use InvalidArgumentException;

trait HasWorkflowConnections
{
    public ?array $insertConnection = null;

    public function selectReadOperation(string $operation): void
    {
        $item = \App\Services\Workflows\WorkflowAmoReadCatalog::availableOperations()[$operation] ?? null;
        if (!$item) return;
        $hadInspector = $this->mountedActions !== [] && $this->isWorkflowInspectorAction($this->getMountedAction());
        $before = WorkflowGraph::nodes($this->workflowActions);
        $this->selectActionType('amocrm_read', openInspector: false);
        $added = array_diff_key(WorkflowGraph::nodes($this->workflowActions), $before);
        foreach ($added as $node) {
            data_set($this->workflowActions, $node['path'].'.config.operation', $operation);
            data_set($this->workflowActions, $node['path'].'.config.body_mode', \App\Services\Workflows\WorkflowEntityQuery::supports($operation) ? 'builder' : 'fields');
            data_set($this->workflowActions, $node['path'].'.name', $this->availableWorkflowNodeName($item['node_name'] ?? (($item['entity_group'] ?? $item['group']).' · '.$item['name']), $node['step']['id']));
        }
        if ($added === []) return;
        $this->syncDefinition();
        if ($hadInspector) {
            $this->resetWorkflowInspectorSchema();
            $this->openWorkflowActionEditor(reset($added)['step']['id']);
            $this->forceRender();
        }
    }

    protected function syncDefinition(): void
    {
        $oldNames = \App\Services\Workflows\WorkflowExpressionCatalog::referenceNames($this->definition['actions'] ?? [], $this->definition);
        $newNames = \App\Services\Workflows\WorkflowExpressionCatalog::referenceNames($this->workflowActions, array_merge($this->definition, ['trigger' => $this->trigger]));
        $this->workflowActions = \App\Services\Workflows\WorkflowExpressionCatalog::remapReferences($this->workflowActions, $oldNames, $newNames);
        $this->definition = array_merge($this->definition, [
            'version' => 2, 'trigger' => $this->trigger, 'actions' => $this->workflowActions,
        ]);
        $this->loadFromDefinition();
    }

    private function enableExplicitConnections(): void
    {
        $this->syncDefinition();
        $this->definition['connections'] = WorkflowGraph::connections($this->definition);
    }

    private function retainSwitchConnections(string $id, array $step): void
    {
        if (!isset($this->definition['connections'])) return;
        $ports = WorkflowGraph::ports($step);
        foreach ($this->definition['connections'] as $index => $edge) {
            if ($edge['sourceId'] !== 'action:'.$id || in_array($edge['sourcePort'], $ports, true)) continue;
            $key = json_encode([$edge['sourceId'], $edge['sourcePort'], $edge['targetId']]);
            unset($this->definition['connections'][$index], $this->definition['canvas_edge_routes'][$key]);
        }
        $this->definition['connections'] = array_values($this->definition['connections']);
    }

    public function openDetachedActionPalette(string $mode = 'action'): void
    {
        $this->cancelActionInsertion();
        $this->switchActionPalette($mode);
    }

    public function cancelActionInsertion(): void
    {
        $this->insertConnection = null;
        $this->insertActionPath = null;
        $this->insertActionIndex = null;
        $this->targetPath = null;
    }

    public function switchActionPalette(string $mode = 'action'): void
    {
        // Selecting a catalogue category must not forget the edge opened with +.
        $this->dispatch('workflow-node-library-open', mode: in_array($mode, ['action', 'query', 'service'], true) ? $mode : 'action');
    }

    public function openAddActionOnConnection(string $source, string $port, ?string $target = null): void
    {
        // Opening a picker is not an edit; materialize connections only on insertion.
        $nodes = WorkflowGraph::nodes($this->workflowActions);
        if (!isset(\App\Services\Workflows\WorkflowStartNodes::all($this->definition)[$source]) && !isset($nodes[$source])) return;
        if (isset($nodes[$source]) && !in_array($port, WorkflowGraph::ports($nodes[$source]['step']), true)) return;
        $this->insertConnection = ['sourceId' => $source, 'sourcePort' => $port, 'targetId' => $target];
        $this->insertActionPath = null;
        $this->insertActionIndex = null;
        $this->targetPath = null;
        $this->dispatch('workflow-node-library-open', mode: 'action');
    }

    public function connectWorkflowNodes(string $source, string $port, string $target, ?string $replaceTarget = null): void
    {
        $this->enableExplicitConnections();
        $definition = $this->definition;
        $definition['connections'] = array_values(array_filter($definition['connections'], fn ($edge) => !(
            $edge['sourceId'] === $source && $edge['sourcePort'] === $port && in_array($edge['targetId'], [$target, $replaceTarget], true)
        )));
        $definition['connections'][] = ['sourceId' => $source, 'sourcePort' => $port, 'targetId' => $target];
        try {
            WorkflowGraph::ordered($definition);
            $nodes = WorkflowGraph::nodes($definition['actions']);
            foreach (WorkflowGraph::loopReturns($definition) as $edge) {
                data_set($definition['actions'], $nodes[$edge['targetId']]['path'].'.config.require_return', true);
            }
            if (\App\Services\Workflows\WorkflowLoopRunner::present($definition)) new \App\Services\Workflows\WorkflowLoopRunner($definition);
        } catch (InvalidArgumentException $exception) {
            Notification::make()->warning()->title(ErrorMessage::forDisplay($exception->getMessage()))->send();
            return;
        }
        $this->definition = $definition;
        $this->workflowActions = $definition['actions'];
        $this->dispatch('workflow-connections-updated');
    }

    public function disconnectWorkflowNodes(string $source, string $port, string $target): void
    {
        $this->enableExplicitConnections();
        $nodes = WorkflowGraph::nodes($this->workflowActions);
        foreach (WorkflowGraph::loopReturns($this->definition) as $edge) {
            data_set($this->workflowActions, $nodes[$edge['targetId']]['path'].'.config.require_return', true);
        }
        $this->syncDefinition();
        $this->definition['connections'] = array_values(array_filter($this->definition['connections'], fn ($edge) => !(
            $edge['sourceId'] === $source && $edge['sourcePort'] === $port && $edge['targetId'] === $target
        )));
        $this->dispatch('workflow-connections-updated');
    }

    public function removeWorkflowAction(string $actionId): void
    {
        $this->enableExplicitConnections();
        $nodes = WorkflowGraph::nodes($this->workflowActions);
        if (!isset($nodes['action:'.$actionId])) return;
        $nodeId = 'action:'.$actionId;
        $edges = $this->definition['connections'];
        $remaining = array_values(array_filter($edges, fn ($edge) =>
            $edge['sourceId'] !== $nodeId && $edge['targetId'] !== $nodeId));
        // Only ordinary nodes have an unambiguous continuation. Removing a
        // condition must not silently execute both its mutually exclusive arms.
        if (!WorkflowGraph::branching($nodes[$nodeId]['step'])) {
            foreach ($edges as $incoming) {
                if ($incoming['targetId'] !== $nodeId) continue;
                foreach ($edges as $outgoing) {
                    if ($outgoing['sourceId'] !== $nodeId || $outgoing['sourcePort'] !== 'output') continue;
                    $edge = array_merge($incoming, ['targetId' => $outgoing['targetId']]);
                    if ($edge['sourceId'] === $edge['targetId']) continue;
                    if (!in_array($edge, $remaining, true)) $remaining[] = $edge;
                }
            }
        }
        $actions = array_values(array_map(function ($entry) {
            $step = $entry['step'];
            unset($step['config']['true_actions'], $step['config']['false_actions']);
            return $step;
        }, array_diff_key($nodes, ['action:'.$actionId => true])));
        try {
            WorkflowGraph::ordered(array_merge($this->definition, ['actions' => $actions, 'connections' => $remaining]));
        } catch (InvalidArgumentException $exception) {
            Notification::make()->warning()->title('Нельзя соединить продолжение ветки')->body(ErrorMessage::forDisplay($exception->getMessage()))->send();
            return;
        }
        $this->workflowActions = $actions;
        $this->definition['connections'] = $remaining;
        unset($this->definition['canvas_layout'][$nodeId]);
        $this->syncDefinition();
    }
}

