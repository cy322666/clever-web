<?php

namespace App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages\Concerns;

use App\Support\ErrorMessage;
use App\Filament\WorkflowBuilder\Resources\WorkflowResource;
use App\Filament\WorkflowBuilder\Resources\WorkflowRunResource;
use App\Models\Workflows\WorkflowRun;
use App\Services\amoCRM\Client;
use App\Services\Workflows\WorkflowNodeCatalog;
use App\Workflows\Engine\WorkflowTestRunner;
use App\Workflows\Actions\WorkflowAmoCrmActionCatalog;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Component;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema as SchemaFacade;
use Illuminate\Support\Str;
use Leek\FilamentWorkflows\Actions\ActionRegistry;
use Leek\FilamentWorkflows\Triggers\TriggerRegistry;
use Throwable;

trait HasWorkflowPageActions
{
    use HasWorkflowIdentity;
    use HasWorkflowImport;
    use HasWorkflowDebugger;
    use HasWorkflowConnections;
    use HasWorkflowClipboard;
    use HasWorkflowCredentials;
    use HasWorkflowStartNodes;
    use HasWorkflowNodeNames;
    use HasWorkflowDraftReferences;

    #[\Livewire\Attributes\Locked]
    public ?array $savedWorkflowEditorState = null;

    public function workflowEditorState(): array
    {
        return [
            'name' => $this->data['name'] ?? '',
            'group_name' => $this->data['group_name'] ?? null,
            'definition' => array_merge($this->definition, ['trigger' => $this->trigger, 'actions' => $this->workflowActions]),
        ];
    }

    public function workflowDraftCatalog(): array
    {
        $actions = [];
        $registry = app(ActionRegistry::class);
        foreach ($registry->getAllWithMetadata() as $item) {
            if (!($item['available'] ?? true) || in_array($item['type'], [...WorkflowAmoCrmActionCatalog::unsupportedWorkflowTypes(), 'run_workflow', 'workflow_filter_list'], true)) continue;
            $actions[$item['type']] = $item + ['defaults' => $registry->getDefaultConfig($item['type']),
                'catalog_visible' => WorkflowNodeCatalog::includesAction($item['type'])];
        }
        $triggers = [];
        $registry = app(TriggerRegistry::class);
        foreach ($registry->getAllWithMetadata() as $item) {
            if (in_array($item['type'], ['date-condition', 'workflow-completed'], true)) continue;
            $item['name'] = WorkflowNodeCatalog::triggerLabel($item['name']);
            $triggers[$item['type']] = $item + ['defaults' => $registry->getDefaultConfig($item['type']),
                'catalog_visible' => WorkflowNodeCatalog::includesTrigger($item['type'])];
        }
        $definition = array_merge($this->definition, ['trigger' => $this->trigger, 'actions' => $this->workflowActions]);
        return ['actions' => $actions, 'triggers' => $triggers,
            'operations' => \App\Services\Workflows\WorkflowAmoReadCatalog::availableOperations(),
            'connections' => \App\Services\Workflows\WorkflowGraph::connections($definition),
            'names' => \App\Services\Workflows\WorkflowExpressionCatalog::referenceNames($this->workflowActions, $definition)];
    }

    public ?string $insertActionPath = null;

    public ?int $insertActionIndex = null;

    public ?string $inlineActionPickerKey = null;

    public ?string $inlineActionPickerPath = null;

    public ?int $inlineActionPickerIndex = null;

    public function cacheHasWorkflowPageActions(): void
    {
        $this->cacheAction($this->workflowHistoryAction());
    }

    public function selectTriggerType(string $type, bool $add = false): void
    {
        if ($this->insertConnection !== null || $this->insertActionPath !== null || $this->targetPath !== null) return;
        if (method_exists($this, 'applyWorkflowInspectorDraft') && !$this->applyWorkflowInspectorDraft(allowInvalid: true)) return;
        if ($add) $this->replacingTriggerNodeId = null;
        $replacingId = $this->replacingTriggerNodeId;
        $replacing = $replacingId !== null;
        $registry = app(TriggerRegistry::class);

        if (!$registry->has($type) || in_array($type, ['date-condition', 'workflow-completed'], true)) {
            Notification::make()
                ->danger()
                ->title(__('filament-workflows::workflows.notifications.invalid_trigger.title'))
                ->send();

            return;
        }

        $start = [
            'type' => $type,
            'config' => $registry->getDefaultConfig($type),
        ];
        $name = $registry->get($type)::name();
        $label = WorkflowNodeCatalog::triggerLabel($name);
        if ($label !== $name) $start['name'] = $label;
        $this->storeTriggerNode($start);
        if ($replacing) unset($this->workflowInspectorDrafts[$replacingId]);

        $this->syncDefinition();
        $this->unmountAction();

        if ($type === 'schedule') {
            $this->resetWorkflowInspectorSchema();
            $this->mountAction('configureTrigger');
        }

        // Mounting settings normally renders only the inspector. Insertion also
        // changes the graph, so its new card must arrive in this same response.
        $this->forceRender();
        $this->dispatch($replacing ? 'workflow-node-replaced' : 'workflow-node-created', nodeId: $this->editingTriggerNodeId);
    }

    protected function workflowMasksAction(): Action
    {
        return Action::make('workflow_masks')
            ->label('Переменные')
            ->icon('heroicon-o-variable')
            ->color('gray')
            ->alpineClickHandler("window.dispatchEvent(new CustomEvent('workflow-masks-open'))");
    }

    protected function workflowHistoryAction(): Action
    {
        return Action::make('workflowHistory')
            ->label('История')
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->url(function (): ?string {
                $record = method_exists($this, 'getRecord') ? $this->getRecord() : null;

                return $record
                    ? WorkflowRunResource::getUrl('index', ['workflow_id' => $record->getKey()])
                    : WorkflowRunResource::getUrl('index');
            });
    }

    protected function duplicateWorkflowAction(): Action
    {
        return Action::make('duplicate_workflow')
            ->label('Дублировать')
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->action(fn() => $this->duplicateCurrentWorkflow());
    }

    protected function deleteWorkflowAction(): DeleteAction
    {
        return DeleteAction::make('deleteWorkflow')
            ->label('Удалить сценарий')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation(false)
            ->modal(false)
            ->successNotificationTitle('Сценарий удалён')
            ->successRedirectUrl(WorkflowResource::getUrl('index'));
    }

    public function duplicateCurrentWorkflow(): void
    {
        $record = method_exists($this, 'getRecord') ? $this->getRecord() : null;

        if (!$record) {
            return;
        }

        try {
            $copy = WorkflowResource::duplicateWorkflow($record);
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->danger()
                ->title('Не удалось скопировать процесс')
                ->body('Ошибка записана в лог. Обновите страницу и попробуйте ещё раз.')
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Копия процесса создана')
            ->body($copy->name)
            ->actions([
                Action::make('open_copy')
                    ->label('Открыть копию')
                    ->url(WorkflowResource::getUrl('edit', ['record' => $copy]))
                    ->openUrlInNewTab(),
            ])
            ->send();
    }

    public function duplicateWorkflowActionStep(string $actionId): void
    {
        $path = $this->findActionPathById($actionId);
        if ($path === null) return;
        $source = data_get($this->workflowActions, $path);
        $ids = array_keys(\App\Services\Workflows\WorkflowGraph::nodes([$source]));
        $clipboard = $this->workflowClipboard;
        try {
            if (!$this->copyWorkflowNodes($ids)) return;
            $map = $this->pasteWorkflowNodes();
        } finally {
            $this->workflowClipboard = $clipboard;
        }
        if (!$map) return;
        $this->dispatch('workflow-nodes-copied', map: $map);

        Notification::make()
            ->success()
            ->title('Шаг скопирован')
            ->send();
    }

    public function reorderWorkflowActions(string $path, int $fromIndex, int $toIndex): void
    {
        $actions = $this->getArrayAtPath($path);
        $count = count($actions);

        if ($count < 2) {
            return;
        }

        $fromIndex = max(0, min($fromIndex, $count - 1));
        $toIndex = max(0, min($toIndex, $count - 1));

        if ($fromIndex === $toIndex || !array_key_exists($fromIndex, $actions)) {
            return;
        }

        $movedAction = $actions[$fromIndex];
        unset($actions[$fromIndex]);

        $actions = array_values($actions);
        array_splice($actions, $toIndex, 0, [$movedAction]);

        $this->setArrayAtPath($path, $actions);
        $this->syncDefinition();
    }

    protected function backToWorkflowListAction(): Action
    {
        return Action::make('back_to_workflow_list')
            ->label('К списку процессов')
            ->icon('heroicon-o-arrow-left')
            ->color('gray')
            ->url(WorkflowResource::getUrl('index'));
    }

    private function workflowHistoryRuns(int $workflowId)
    {
        $query = WorkflowRun::query()
            ->where('user_id', Auth::id())
            ->where('workflow_id', $workflowId)
            ->with(['workflow', 'latestStep', 'triggeredBy'])
            ->withCount('steps')
            ->latest('created_at')
            ->limit(50);

        if (SchemaFacade::hasTable('workflow_run_entities')) {
            $query->with('entityLinks');
        }

        return $query->get();
    }

    public function refreshWorkflowReference(): void
    {
        try {
            $account = Auth::user()?->resolveAmoAccountForWidget('workflows', false);

            if (!$account) {
                Notification::make()
                    ->title('amoCRM аккаунт не найден')
                    ->danger()
                    ->send();

                return;
            }

            new Client($account);

            $exitCode = Artisan::call('app:sync', ['account' => $account->id]);

            if ($exitCode !== 0) {
                throw new \RuntimeException(trim(Artisan::output()) ?: 'Команда синхронизации завершилась с ошибкой.');
            }

            Notification::make()
                ->title('Справочник обновлен')
                ->body('Поля, воронки, этапы и ответственные amoCRM загружены заново.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Workflow reference refresh failed', [
                'user_id' => Auth::id(),
                'account_id' => $account->id ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            Notification::make()
                ->title('Не удалось обновить справочник')
                ->body(ErrorMessage::forDisplay($e->getMessage()))
                ->danger()
                ->send();
        }
    }

    /**
     * @return array<int, Component>
     */
    protected function getTestInputFormSchema(): array
    {
        return [];
    }

    public function runWorkflowTest(): void
    {
        $this->testInputs['_workflow_id'] = method_exists($this, 'getRecord')
            ? $this->getRecord()?->getKey()
            : null;

        try {
            $this->syncDefinition();

            /** @var WorkflowTestRunner $testRunner */
            $testRunner = app(WorkflowTestRunner::class);
            $testModel = $this->resolveWorkflowTestModel();

            $this->testResults = $testRunner->test(
                definition: $this->definition,
                testInputs: $this->testInputs,
                testModel: $testModel,
            );

            if ($this->testResults['success'] ?? false) {
                Notification::make()
                    ->success()
                    ->title('Тест выполнен')
                    ->body('Результаты теста показаны в этом окне.')
                    ->send();

                return;
            }

            Notification::make()
                ->danger()
                ->title('Тест завершился с ошибкой')
                ->body(ErrorMessage::forDisplay($this->testResults['error'] ?? 'Посмотрите детали в результате теста.'))
                ->send();
        } catch (Throwable $e) {
            Log::error('Workflow test failed before result rendering', [
                'workflow_id' => $this->testInputs['_workflow_id'] ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $this->testResults = [
                'tested' => true,
                'success' => false,
                'trigger' => null,
                'steps' => [],
                'variables' => [],
                'error' => ErrorMessage::forDisplay($e->getMessage()),
                'completed_at' => now()->toIso8601String(),
            ];

            Notification::make()
                ->danger()
                ->title('Тест не запустился')
                ->body(ErrorMessage::forDisplay($e->getMessage()))
                ->persistent()
                ->send();
        }
    }

    private function resolveWorkflowTestModel(): ?Model
    {
        $triggerModelClass = $this->getTriggerModelClass();

        if (!$triggerModelClass) {
            return null;
        }

        if (!empty($this->testInputs['_model_id'])) {
            /** @var class-string<Model> $triggerModelClass */
            $model = $triggerModelClass::find($this->testInputs['_model_id']);

            if (!$model) {
                Notification::make()
                    ->warning()
                    ->title('Запись для теста не найдена')
                    ->body('ID записи: ' . $this->testInputs['_model_id'])
                    ->send();
            }

            return $model;
        }

        try {
            /** @var class-string<Model> $triggerModelClass */
            return method_exists($triggerModelClass, 'factory')
                ? $triggerModelClass::factory()->make()
                : null;
        } catch (Throwable $e) {
            Log::warning('Workflow test model factory failed', [
                'model' => $triggerModelClass,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function openAddActionAtPath(string $path, int $index): void
    {
        $this->openActionPalette($path, max(0, $index));
    }

    public function openAddActionForPath(string $path): void
    {
        $this->openActionPalette($path);
    }

    private function openActionPalette(string $path, ?int $index = null): void
    {
        $this->closeInlineActionPicker();

        $this->insertActionPath = $path;
        $this->insertActionIndex = $index;
        $this->targetPath = $path !== '' ? $path : null;

        $this->dispatch('workflow-node-library-open', mode: 'action');
    }

    public function toggleInlineActionPicker(?string $path = '', ?int $index = null): void
    {
        $path = (string)($path ?? '');
        $index = $index === null ? null : max(0, (int)$index);
        $key = $this->inlineActionPickerKey($path, $index);

        if ($this->inlineActionPickerKey === $key) {
            $this->closeInlineActionPicker();

            return;
        }

        $this->inlineActionPickerKey = $key;
        $this->inlineActionPickerPath = $path;
        $this->inlineActionPickerIndex = $index;
        $this->insertActionPath = $path;
        $this->insertActionIndex = $index;
        $this->targetPath = $path !== '' ? $path : null;
    }

    public function closeInlineActionPicker(): void
    {
        $this->inlineActionPickerKey = null;
        $this->inlineActionPickerPath = null;
        $this->inlineActionPickerIndex = null;
        $this->insertActionPath = null;
        $this->insertActionIndex = null;
        $this->targetPath = null;
    }

    public function inlineActionPickerKey(string $path = '', ?int $index = null): string
    {
        return $path . ':' . ($index === null ? 'end' : (string)max(0, $index));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getInlineWorkflowActionOptions(): array
    {
        return app(ActionRegistry::class)->getAllWithMetadata();
    }

    public function addWorkflowBlock(): void
    {
        $this->addWorkflowBlockAt(count($this->getArrayAtPath('')));
    }

    public function addWorkflowRootCondition(): void
    {
        if (!$this->trigger) {
            $this->mountAction('selectTrigger');

            return;
        }

        $actions = array_values($this->getArrayAtPath(''));
        $rootAction = $actions[0] ?? null;

        if (is_array($rootAction) && ($rootAction['type'] ?? null) === 'control-condition') {
            $rootActionId = (string)($rootAction['id'] ?? '');

            if ($rootActionId !== '') {
                $this->addWorkflowInlineCondition($rootActionId);
            }

            return;
        }

        $registry = app(ActionRegistry::class);
        $type = 'control-condition';

        if (!$registry->has($type)) {
            Notification::make()
                ->danger()
                ->title('Блок условий недоступен')
                ->send();

            return;
        }

        $actionId = 'step_' . Str::lower(Str::ulid()->toBase32());
        $config = $this->prepareWorkflowActionConfig($type, $registry->getDefaultConfig($type), '', 0);
        $config['logic'] = $config['logic'] ?? 'and';
        $config['conditions'] = [];
        $config['true_actions'] = array_values(
            array_filter(
                $actions,
                fn(mixed $action): bool => is_array($action) && ($action['type'] ?? null) !== $type,
            )
        );
        $config['false_actions'] = [];

        $rootCondition = [
            'id' => $actionId,
            'type' => $type,
            'componentType' => $type,
            'config' => $config,
        ];

        $conditionBlocks = array_values(
            array_filter(
                $actions,
                fn(mixed $action): bool => is_array($action) && ($action['type'] ?? null) === $type,
            )
        );

        $this->setArrayAtPath('', array_merge([$rootCondition], $conditionBlocks));
        $this->syncDefinition();
        $this->addWorkflowInlineCondition($actionId);
    }

    public function addWorkflowBlockAt(int $index): void
    {
        if (!$this->trigger) {
            $this->mountAction('selectTrigger');

            return;
        }

        $registry = app(ActionRegistry::class);
        $type = 'control-condition';

        if (!$registry->has($type)) {
            Notification::make()
                ->danger()
                ->title('Блок условий недоступен')
                ->send();

            return;
        }

        $actions = $this->getArrayAtPath('');
        $index = min(count($actions), max(0, $index));
        $actionId = 'step_' . Str::lower(Str::ulid()->toBase32());
        $config = $this->prepareWorkflowActionConfig($type, $registry->getDefaultConfig($type), '', $index);
        $config['logic'] = $config['logic'] ?? 'and';
        $config['conditions'] = [];
        $config['true_actions'] = [];
        $config['false_actions'] = [];

        $action = [
            'id' => $actionId,
            'type' => $type,
            'componentType' => $type,
            'config' => $config,
        ];

        array_splice($actions, $index, 0, [$action]);

        $this->setArrayAtPath('', $actions);
        $this->syncDefinition();
    }

    public function updateWorkflowBlockDelay(string $actionId, mixed $seconds): void
    {
        $seconds = max(0, min(30, (int)$seconds));
        $actions = $this->getArrayAtPath('');

        foreach ($actions as $index => $action) {
            if (($action['id'] ?? null) !== $actionId) {
                continue;
            }

            $actions[$index]['config']['delay'] = $seconds > 0
                ? ['mode' => 'after_seconds', 'seconds' => $seconds]
                : ['mode' => 'immediate'];

            break;
        }

        $this->setArrayAtPath('', $actions);
        $this->syncDefinition();
    }

    public function addWorkflowInlineCondition(string $actionId): void
    {
        $config = $this->getWorkflowConditionConfig($actionId);

        if ($config === null) {
            return;
        }

        $config['logic'] = $config['logic'] ?? 'and';
        $conditions = array_values(
            array_filter(
                (array)($config['conditions'] ?? []),
                fn($condition): bool => is_array($condition),
            )
        );

        $conditions[] = [
            'join' => ($config['logic'] ?? 'and') === 'or' ? 'or' : 'and',
            'left' => '',
            'operator' => 'equals',
            'right' => '',
        ];

        $config['conditions'] = $this->normalizeInlineConditionJoins($conditions);
        $this->setWorkflowConditionConfig($actionId, $config);
    }

    public function removeWorkflowInlineCondition(string $actionId, int $conditionIndex): void
    {
        $config = $this->getWorkflowConditionConfig($actionId);

        if ($config === null) {
            return;
        }

        $conditions = array_values(
            array_filter(
                (array)($config['conditions'] ?? []),
                fn($condition): bool => is_array($condition),
            )
        );

        if (!array_key_exists($conditionIndex, $conditions)) {
            return;
        }

        unset($conditions[$conditionIndex]);
        $config['conditions'] = $this->normalizeInlineConditionJoins(array_values($conditions));
        $this->setWorkflowConditionConfig($actionId, $config);
    }

    public function updateWorkflowInlineConditionLogic(string $actionId, mixed $logic): void
    {
        $config = $this->getWorkflowConditionConfig($actionId);

        if ($config === null) {
            return;
        }

        $config['logic'] = $logic === 'or' ? 'or' : 'and';
        $conditions = array_values(
            array_filter(
                (array)($config['conditions'] ?? []),
                fn($condition): bool => is_array($condition),
            )
        );

        foreach ($conditions as $index => $condition) {
            $conditions[$index]['join'] = $index === 0 ? 'and' : $config['logic'];
        }

        $config['conditions'] = $conditions;
        $this->setWorkflowConditionConfig($actionId, $config);
    }

    public function updateWorkflowInlineCondition(
        string $actionId,
        int $conditionIndex,
        string $field,
        mixed $value
    ): void {
        if (!in_array($field, ['left', 'operator', 'right', 'join'], true)) {
            return;
        }

        $config = $this->getWorkflowConditionConfig($actionId);

        if ($config === null) {
            return;
        }

        $conditions = array_values(
            array_filter(
                (array)($config['conditions'] ?? []),
                fn($condition): bool => is_array($condition),
            )
        );

        if (!array_key_exists($conditionIndex, $conditions)) {
            return;
        }

        if ($field === 'join') {
            $conditions[$conditionIndex][$field] = $conditionIndex === 0
                ? 'and'
                : ($value === 'or' ? 'or' : 'and');
        } else {
            $conditions[$conditionIndex][$field] = is_scalar($value) ? trim((string)$value) : '';
        }

        if ($field === 'operator' && in_array($conditions[$conditionIndex][$field], [
                'is_empty',
                'is_not_empty',
                'is_null',
                'is_not_null',
                'is_true',
                'is_false',
            ], true)) {
            $conditions[$conditionIndex]['right'] = '';
        }

        $config['conditions'] = $this->normalizeInlineConditionJoins($conditions);
        $this->setWorkflowConditionConfig($actionId, $config);
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @return array<int, array<string, mixed>>
     */
    private function normalizeInlineConditionJoins(array $conditions): array
    {
        foreach ($conditions as $index => $condition) {
            $conditions[$index]['join'] = $index === 0
                ? 'and'
                : (($condition['join'] ?? 'and') === 'or' ? 'or' : 'and');
        }

        return $conditions;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getWorkflowConditionConfig(string $actionId): ?array
    {
        $path = $this->findActionPathById($actionId);

        if ($path === null) {
            return null;
        }

        $action = data_get($this->workflowActions, $path);

        if (!is_array($action) || ($action['type'] ?? null) !== 'control-condition') {
            return null;
        }

        return is_array($action['config'] ?? null) ? $action['config'] : [];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function setWorkflowConditionConfig(string $actionId, array $config): void
    {
        $path = $this->findActionPathById($actionId);

        if ($path === null) {
            return;
        }

        data_set($this->workflowActions, $path . '.config', $config);
        $this->syncDefinition();
    }

    public function toggleWorkflowActionDisabled(string $actionId): void
    {
        $path = $this->findActionPathById($actionId);

        if ($path === null) {
            return;
        }

        $disabledPath = $path . '.disabled';
        data_set($this->workflowActions, $disabledPath, ! (bool) data_get($this->workflowActions, $disabledPath, false));
        $this->syncDefinition();
    }

    public function selectActionType(string $type, bool $openInspector = true): void
    {
        $hadInspector = $this->mountedActions !== [] && $this->isWorkflowInspectorAction($this->getMountedAction());
        if (method_exists($this, 'applyWorkflowInspectorDraft') && !$this->applyWorkflowInspectorDraft(allowInvalid: true)) return;
        $registry = app(ActionRegistry::class);

        if (in_array($type, array_merge(WorkflowAmoCrmActionCatalog::unsupportedWorkflowTypes(), ['run_workflow', 'workflow_filter_list']), true)) {
            Notification::make()
                ->warning()
                ->title('Действие пока недоступно')
                ->body('Мы скрыли его из выбора, пока для него нет стабильного исполнителя.')
                ->send();

            return;
        }

        if (!$registry->has($type)) {
            Notification::make()
                ->danger()
                ->title(__('filament-workflows::workflows.notifications.invalid_action.title'))
                ->send();

            return;
        }

        if ($this->insertConnection !== null) {
            $source = \App\Services\Workflows\WorkflowGraph::nodes($this->workflowActions)[$this->insertConnection['sourceId']]['step'] ?? [];
            if (\App\Services\Workflows\WorkflowGraph::terminal($source)) {
                Notification::make()->warning()->title('После ноды «Ошибка» нельзя добавлять продолжение.')->send();
                return;
            }
            if (\App\Services\Workflows\WorkflowGraph::terminal(['type' => $type]) && filled($this->insertConnection['targetId'])) {
                Notification::make()->warning()->title('Ноду «Ошибка» можно добавить только в конец ветки.')->send();
                return;
            }
        }
        if ($type === 'workflow_loop') $this->enableExplicitConnections();
        $path = (string)($this->insertActionPath ?? $this->targetPath ?? '');

        $detached = $this->insertConnection === null && $this->insertActionPath === null && $this->targetPath === null;
        if ($detached || $this->insertConnection !== null) $this->enableExplicitConnections();
        $actions = $this->getArrayAtPath($path);
        $index = $this->insertActionIndex ?? count($actions);
        $index = min(max(0, (int)$index), count($actions));
        if (!$detached && $this->insertConnection === null
            && ((\App\Services\Workflows\WorkflowGraph::terminal(['type' => $type]) && $index < count($actions))
                || ($index > 0 && \App\Services\Workflows\WorkflowGraph::terminal($actions[$index - 1])))) {
            Notification::make()->warning()->title('Нода «Ошибка» должна быть последней в ветке.')->send();
            return;
        }
        $config = $this->prepareWorkflowActionConfig($type, $registry->getDefaultConfig($type), $path, $index);
        if (in_array($type, ['condition', 'control-condition'], true)) {
            $config['has_true_branch'] = true;
            $config['has_false_branch'] = true;
            $config['true_actions'] = [];
            $config['false_actions'] = [];
        }

        $actionId = 'step_' . Str::lower(Str::ulid()->toBase32());
        $newAction = [
            'id' => $actionId,
            'name' => $this->availableWorkflowNodeName($this->getWorkflowActionMetadata($type, $config)['name'] ?? 'Нода'),
            'type' => $type,
            'componentType' => str_starts_with($type, 'control-') ? $type : 'task',
            'config' => $config,
        ];

        array_splice($actions, $index, 0, [$newAction]);
        $this->enableConditionBranchForPath($path);
        $this->setArrayAtPath($path, $actions);

        if ($this->insertConnection !== null) {
            $connection = $this->insertConnection;
            $this->syncDefinition();
            if ($connection['targetId']) $this->disconnectWorkflowNodes($connection['sourceId'], $connection['sourcePort'], $connection['targetId']);
            $this->connectWorkflowNodes($connection['sourceId'], $connection['sourcePort'], 'action:'.$actionId);
            if ($connection['targetId']) {
                $this->connectWorkflowNodes('action:'.$actionId, $type === 'workflow_loop' ? 'each' : ($type === 'control-condition' ? 'yes' : 'output'), $connection['targetId']);
            } elseif ($connection['sourcePort'] === 'each'
                && \App\Services\Workflows\WorkflowGraph::loop(\App\Services\Workflows\WorkflowGraph::nodes($this->workflowActions)[$connection['sourceId']]['step'] ?? [])) {
                // Replacing the empty loop-body placeholder closes the iteration.
                // Further actions can be inserted into this return edge.
                $returnPorts = $type === 'workflow_loop' ? ['done'] : \App\Services\Workflows\WorkflowGraph::ports($newAction);
                foreach ($returnPorts as $returnPort) {
                    $this->connectWorkflowNodes('action:'.$actionId, $returnPort, $connection['sourceId']);
                }
            }
        }
        $this->insertConnection = null;

        $this->insertActionPath = null;
        $this->insertActionIndex = null;
        $this->targetPath = null;
        $this->inlineActionPickerKey = null;
        $this->inlineActionPickerPath = null;
        $this->inlineActionPickerIndex = null;
        $this->editingActionId = null;
        $this->isNewAction = false;

        $this->syncDefinition();
        $this->unmountAction();

        if ($hadInspector && $openInspector) {
            $this->resetWorkflowInspectorSchema();
            $this->openWorkflowActionEditor($actionId);
            $this->forceRender();
        }

        $this->dispatch('workflow-node-library-open', mode: 'action');
        if (isset($connection)) {
            $this->dispatch('workflow-node-inserted', nodeId: 'action:'.$actionId, sourceId: $connection['sourceId'], sourcePort: $connection['sourcePort'], targetId: $connection['targetId']);
        } elseif ($detached) {
            $this->dispatch('workflow-node-created', nodeId: 'action:'.$actionId);
        }
    }

    private function isConditionBranchPath(string $path): bool
    {
        return str_contains($path, '.config.true_actions')
            || str_contains($path, '.config.false_actions')
            || str_starts_with($path, 'config.true_actions')
            || str_starts_with($path, 'config.false_actions');
    }

    private function enableConditionBranchForPath(string $path): void
    {
        if (!preg_match('/^(.*)\\.config\\.(true_actions|false_actions)(?:\\.|$)/', $path, $matches)) {
            return;
        }

        $conditionPath = trim((string)($matches[1] ?? ''), '.');
        $branchKey = $matches[2] === 'false_actions' ? 'has_false_branch' : 'has_true_branch';
        $flagPath = $conditionPath !== ''
            ? $conditionPath . '.config.' . $branchKey
            : 'config.' . $branchKey;

        data_set($this->workflowActions, $flagPath, true);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function prepareWorkflowActionConfig(string $type, array $config, string $path, int $index): array
    {
        if ($type !== 'amocrm_find_entity') {
            return $config;
        }

        $entity = (string)($config['target_entity'] ?? 'lead');
        $config['context_key'] = $this->nextFindResultKey($entity, $path, $index);

        return $config;
    }

    private function nextFindResultKey(string $entity, string $path, int $insertIndex): string
    {
        $entity = in_array($entity, ['lead', 'contact', 'company', 'customer'], true) ? $entity : 'lead';
        $actions = array_slice($this->getArrayAtPath($path), 0, max(0, $insertIndex));
        $count = 0;

        foreach ($actions as $action) {
            if (!is_array($action) || ($action['type'] ?? null) !== 'amocrm_find_entity') {
                continue;
            }

            if ((string)($action['config']['target_entity'] ?? 'lead') === $entity) {
                $count++;
            }
        }

        return 'found_' . $entity . '_' . ($count + 1);
    }

    /**
     * @return array<int, Component>
     */
    protected function getWorkflowActionConfigSchema(): array
    {
        $action = $this->getEditingWorkflowAction();

        if (!$action) {
            return [];
        }

        return app(ActionRegistry::class)->getConfigSchema(
            $action['type'],
            $this->getTriggerModelClass(),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    protected function updateWorkflowActionConfig(string $actionId, array $config, ?string $name = null): void
    {
        $path = $this->findActionPathById($actionId);

        if ($path === null) {
            return;
        }

        $data = &$this->workflowActions;

        foreach (explode('.', $path) as $key) {
            $data = &$data[$key];
        }

        if ($name !== null) {
            $data['name'] = $name;
        }

        $existingConfig = $data['config'] ?? [];
        if ($data['type'] === 'telegram_send_message') {
            $config = \App\Workflows\Actions\TelegramSendMessageAction::protectConfig($config, $existingConfig);
        }

        foreach (['true_actions', 'false_actions', 'has_true_branch', 'has_false_branch'] as $key) {
            if (isset($existingConfig[$key]) && !isset($config[$key])) {
                $config[$key] = $existingConfig[$key];
            }
        }

        $data['config'] = $config;
        unset($data);
        $this->syncDefinition();
    }
}
