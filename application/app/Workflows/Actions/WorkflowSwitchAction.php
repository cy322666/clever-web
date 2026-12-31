<?php

namespace App\Workflows\Actions;

use App\Services\Workflows\WorkflowConditionSelection;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Leek\FilamentWorkflows\Context\WorkflowContext;

final class WorkflowSwitchAction extends ControlConditionAction
{
    public static function workflowType(): string { return 'workflow_switch'; }
    public static function workflowName(): string { return 'Switch'; }
    public static function workflowDescription(): string
    {
        return 'Проверяет ветки по порядку и выбирает первую подходящую. Если совпадений нет, выбирает «Иначе».';
    }

    public static function workflowDefaultConfig(): array
    {
        $rule = ['label' => '', 'left' => '', 'operator' => 'equals', 'right' => ''];

        return ['conditions' => [['id' => 'case_1'] + $rule, ['id' => 'case_2'] + $rule]];
    }

    public static function workflowConfigSchema(?string $modelClass = null): array
    {
        return [
            Repeater::make('conditions')
                ->label('Ветки')->hiddenLabel()
                ->schema([
                    Hidden::make('id')->afterStateHydrated(static function (Hidden $component, ?string $state): void {
                        if (blank($state)) $component->state('case_'.\Illuminate\Support\Str::uuid());
                    }),
                    TextInput::make('label')->label('Название ветки')->hiddenLabel()->placeholder('Название ветки'),
                    self::ruleFields(),
                ])
                ->columns(1)->reorderable()->minItems(1)
                ->default(self::workflowDefaultConfig()['conditions'])
                ->addActionLabel('Добавить ветку')
                ->extraAttributes(['class' => 'workflow-condition-rules workflow-switch-rules']),
        ];
    }

    public static function validPort(mixed $port): bool
    {
        return $port === 'fallback' || (is_string($port) && preg_match('/^case_[a-zA-Z0-9_-]+$/D', $port));
    }

    /** Edges are keyed by a stable ID, independent of the branch order and label. */
    public static function labels(array $config): array
    {
        $labels = [];
        $rules = $config['conditions'] ?? [];
        foreach (is_array($rules) ? array_values($rules) : [] as $index => $rule) {
            $id = $rule['id'] ?? null;
            if ($id === 'fallback' || !self::validPort($id)) continue;
            $label = is_string($rule['label'] ?? null) ? trim($rule['label']) : '';
            $labels[$id] = $label !== '' ? $label : 'Ветка '.($index + 1);
        }

        return $labels + ['fallback' => 'Иначе'];
    }

    public static function ports(array $config): array
    {
        return array_keys(self::labels($config));
    }

    public static function getConfiguredDescription(array $config): string
    {
        return e(implode(', ', self::labels($config)));
    }

    /** Drafts can contain empty comparisons, but their connection IDs must be unambiguous. */
    public static function portIssue(array $config): ?string
    {
        $rules = $config['conditions'] ?? [];
        if (!is_array($rules)) return 'Некорректный список веток Switch.';

        $seen = ['fallback' => true];
        foreach ($rules as $rule) {
            $id = $rule['id'] ?? null;
            if (!self::validPort($id) || isset($seen[$id])) return 'У каждой ветки Switch должен быть уникальный ID.';
            $seen[$id] = true;
        }

        return null;
    }

    public function validateWorkflowConfig(array $config): array
    {
        if ($issue = self::portIssue($config)) return ['valid' => false, 'errors' => [$issue]];
        if (empty($config['conditions'])) return ['valid' => false, 'errors' => ['Добавьте хотя бы одну ветку Switch.']];

        $errors = [];
        foreach (array_values($config['conditions']) as $index => $rule) {
            $number = $index + 1;
            if (!is_string($rule['label'] ?? '')) $errors[] = "Проверьте название ветки №$number.";
            if (blank($rule['left'] ?? null)) $errors[] = "Укажите проверяемое значение в ветке №$number.";
            $operator = $rule['operator'] ?? null;
            if (!is_string($operator) || !isset(self::RULE_OPERATORS[$operator])) {
                $errors[] = "Выберите оператор в ветке №$number.";
            } elseif (!in_array($operator, ['is_true', 'is_false', 'is_empty', 'is_not_empty'], true)
                && blank($rule['right'] ?? null) && !WorkflowConditionSelection::fromCondition($rule)) {
                $errors[] = "Укажите значение для сравнения в ветке №$number.";
            }
        }

        return ['valid' => !$errors, 'errors' => $errors];
    }

    public function validateResolvedConfig(array $raw, array $resolved, ?WorkflowContext $context = null): array
    {
        // Each expression is checked in handle() only when its branch is reached.
        return $this->validateWorkflowConfig($raw);
    }

    // The vendor action wrapper resolves the entire config eagerly. A later branch may
    // refer to absent data and must never be evaluated after an earlier match.
    public function executeInWorkflow(array $config, WorkflowContext $context): array
    {
        return $this->handle($config, $context);
    }

    public function handle(array $config, ?WorkflowContext $context = null): array
    {
        $validation = $this->validateWorkflowConfig($config);
        if (!$validation['valid']) return ['success' => false, 'error' => implode(' ', $validation['errors'])];

        $port = 'fallback';
        try {
            foreach (array_values($config['conditions']) as $index => $rule) {
                $result = $this->evaluateConditionWithDetails($rule, $context);
                $values = ['left' => $result['left_value'], 'right' => $result['right_value']];
                $errors = self::resolutionErrors($rule, $values, $index, $context);
                if ($errors) return ['success' => false, 'error' => implode(' ', $errors)];
                if ($result['passed']) {
                    $port = $rule['id'];
                    break;
                }
            }
        } catch (\Throwable $error) {
            return ['success' => false, 'error' => $error->getMessage()];
        }

        return ['success' => true, 'output' => ['port' => $port, 'label' => self::labels($config)[$port]]];
    }
}
