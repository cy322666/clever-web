<?php

namespace App\Workflows\Actions;

use App\Forms\Components\WorkflowValueInput;
use Leek\FilamentWorkflows\Concerns\WorkflowAction;
use Leek\FilamentWorkflows\Context\WorkflowContext;

class WorkflowErrorAction
{
    use WorkflowAction;

    public static function workflowType(): string { return 'workflow_error'; }
    public static function workflowName(): string { return 'Ошибка'; }
    public static function workflowDescription(): string { return 'Завершить транзакцию с указанной ошибкой'; }
    public static function workflowIcon(): string { return 'heroicon-o-x-circle'; }
    public static function workflowColor(): string { return 'danger'; }
    public static function workflowCategory(): string { return 'Управление потоком'; }
    public static function workflowDefaultConfig(): array { return ['message' => '']; }

    public static function workflowConfigSchema(?string $modelClass = null): array
    {
        return [WorkflowValueInput::make('message')->label('Текст ошибки')->multiline()->required()];
    }

    public function handle(array $config, ?WorkflowContext $context = null): array
    {
        $message = $config['message'] ?? null;

        return [
            'success' => false,
            'error' => is_string($message) && trim($message) !== '' ? trim($message) : 'Укажите текст ошибки.',
        ];
    }
}
