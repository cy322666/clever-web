<?php

namespace App\Services\Workflows;

use App\Workflows\Actions\TelegramSendMessageAction;
use App\Workflows\Actions\WorkflowAmoCrmActionCatalog;
use Leek\FilamentWorkflows\Actions\ActionRegistry;
use Leek\FilamentWorkflows\Triggers\TriggerRegistry;

/** Static validation only: never resolves event variables or calls external services. */
final class WorkflowDefinitionValidator
{
    public static function issues(array $definition): array
    {
        $errors = [];
        try { $nodes = WorkflowGraph::ordered($definition); }
        catch (\InvalidArgumentException $error) { return [$error->getMessage()]; }
        try { if (WorkflowLoopRunner::present($definition)) new WorkflowLoopRunner($definition); }
        catch (\InvalidArgumentException $error) { return [$error->getMessage()]; }
        $starts = WorkflowStartNodes::all($definition);
        if ($starts === []) $errors[] = 'Добавьте триггер запуска.';
        foreach ($starts as $start) {
            if (!app(TriggerRegistry::class)->has($start['type'] ?? '')) $errors[] = 'Неизвестный триггер запуска.';
        }
        $registry = app(ActionRegistry::class);
        $metadata = collect($registry->getAllWithMetadata())->keyBy('type');
        $names = WorkflowExpressionCatalog::referenceNames($definition['actions'] ?? [], $definition);
        $references = array_merge(array_keys($names), array_values($names));
        foreach ($nodes as $entry) {
            $step = $entry['step'];
            if ($step['disabled'] ?? false) continue;
            $type = $step['type'] ?? '';
            $label = $names[$step['id']] ?? 'Нода';
            $prefix = '«'.$label.'»: ';
            if (!app(ActionRegistry::class)->has($type) || in_array($type, WorkflowAmoCrmActionCatalog::unsupportedWorkflowTypes(), true)) {
                $errors[] = $prefix.'действие не поддерживается.';
                continue;
            }
            $config = $step['config'] ?? [];
            foreach (self::configIssues($type, $config) as $error) $errors[] = $prefix.$error;
            if ($type === 'http_request') $config = WorkflowHttpBody::activeConfig($config);
            if (($config['body_mode'] ?? '') !== 'json') unset($config['json_body']);
            unset($config['true_actions'], $config['false_actions'], $config['javascript_code']);
            array_walk_recursive($config, function ($value) use (&$errors, $prefix, $references): void {
                if (!is_string($value)) return;
                if (substr_count($value, '{{') !== substr_count($value, '}}')) $errors[] = $prefix.'незакрытая переменная {{ … }}.';
                $quoted = '("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')';
                preg_match_all('/(?:\$node\[|\$\()\s*'.$quoted.'\s*[\])]/u', $value, $matches);
                foreach ($matches[1] as $literal) {
                    $reference = $literal[0] === '"' ? json_decode($literal, true) : str_replace(["\\'", '\\\\'], ["'", '\\'], substr($literal, 1, -1));
                    if (!in_array($reference, $references, true)) $errors[] = $prefix.'ссылка на отсутствующую ноду «'.$reference.'».';
                }
            });
        }

        return array_values(array_unique($errors));
    }

    public static function configIssues(string $type, array $config): array
    {
        $errors = [];
        if ($type === 'workflow_set_variable') {
            try { \App\Workflows\Actions\WorkflowSetVariableAction::validateAssignments($config['assignments'] ?? null); }
            catch (\InvalidArgumentException $error) { $errors[] = $error->getMessage(); }
        }
        if ($type === 'workflow_switch') {
            $errors = (new \App\Workflows\Actions\WorkflowSwitchAction)->validateWorkflowConfig($config)['errors'];
        }
        if ($type === 'workflow_loop') {
            try { \App\Workflows\Actions\WorkflowLoopAction::iterationLimit($config); }
            catch (\InvalidArgumentException $error) { $errors[] = $error->getMessage(); }
            if (!self::expression($config['items'] ?? null)) {
                try { \App\Workflows\Actions\WorkflowLoopAction::items($config['items'] ?? null); }
                catch (\InvalidArgumentException $error) { $errors[] = $error->getMessage(); }
            }
        }
        $required = match ($type) {
            'amocrm_start_salesbot' => ['bot_id' => 'Выберите SalesBot.'],
            'amocrm_create_contact', 'amocrm_create_company' => ['name' => 'Укажите название создаваемой сущности.'],
            'amocrm_add_note' => ['text' => 'Заполните текст примечания.'],
            'amocrm_create_task' => ['text' => 'Заполните текст задачи.'],
            'amocrm_change_lead_status' => ['status_id' => 'Выберите этап сделки.'],
            'http_request' => ['url' => 'Укажите URL запроса.'],
            'workflow_javascript' => ['javascript_code' => 'Заполните JavaScript-код.'],
            'workflow_delay' => ['seconds' => 'Укажите длительность задержки.'],
            'workflow_error' => ['message' => 'Укажите текст ошибки.'],
            'telegram_send_message' => ['chat_id' => 'Укажите чат.', 'text' => 'Заполните сообщение.'],
            'amocrm_read' => ['operation' => 'Выберите операцию чтения.'],
            'run_workflow' => ['workflow_id' => 'Выберите запускаемый процесс.'],
            default => [],
        };
        if (($config['body_mode'] ?? null) === 'json') {
            if (str_starts_with($type, 'amocrm_')) $errors[] = 'Ввод JSON отключён. Заполните параметры ноды через поля.';
            try { $body = WorkflowJsonBody::parse($config['json_body'] ?? null); }
            catch (\InvalidArgumentException $error) { $errors[] = $error->getMessage(); $body = []; }
            if ($type === 'amocrm_create_task') {
                $config = array_merge($config, $body);
                $required += ['entity_id' => 'Укажите ID сущности в JSON задачи.', 'entity_type' => 'Укажите тип сущности в JSON задачи.'];
                if (filled($body['entity_type'] ?? null) && !self::expression($body['entity_type']) && !in_array($body['entity_type'], ['leads', 'contacts', 'companies', 'customers'], true)) $errors[] = 'Неизвестный тип сущности в JSON задачи.';
            }
        }
        foreach ($required as $key => $message) if (blank($config[$key] ?? null)) $errors[] = $message;
        if ($type === 'workflow_error' && isset($config['message']) && !is_string($config['message'])) {
            $errors[] = 'Текст ошибки должен быть строкой.';
        }
        $optionalLink = in_array($type, ['amocrm_create_contact','amocrm_create_company'], true);
        $targetId = $config['target_entity_id'] ?? $config['entity_id'] ?? null;
        if (($config['entity_source'] ?? null) === 'manual' && blank($targetId)
            && (!$optionalLink || filled($config['target_entity'] ?? null))) $errors[] = 'Укажите ID сущности.';
        if ($optionalLink && filled($targetId) && blank($config['target_entity'] ?? null)) $errors[] = 'Выберите сущность для привязки.';
        foreach (['bot_id', 'target_entity_id', 'entity_id', 'pipeline_id', 'status_id', 'responsible_user_id', 'task_type_id', 'workflow_id'] as $key) {
            $value = $config[$key] ?? null;
            if (filled($value) && !self::expression($value) && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) $errors[] = $key.': нужен положительный целый ID или переменная.';
        }
        if ($type === 'workflow_delay' && isset($config['seconds']) && !self::expression($config['seconds'])
            && !\App\Workflows\Actions\WorkflowDelayAction::validSeconds($config['seconds'])) $errors[] = 'Задержка должна быть целым числом от 0 до 15 секунд.';
        if ($type === 'http_request' && filled($config['url'] ?? null) && !self::expression($config['url'])) {
            $url = parse_url((string) $config['url']);
            if (!$url || empty($url['host']) || !in_array($url['scheme'] ?? '', ['http', 'https'], true) || isset($url['user']) || isset($url['pass'])) $errors[] = 'Нужен корректный HTTP(S) URL без логина и пароля.';
        }
        if ($type === 'http_request') {
            if (!is_string($config['headers'] ?? null) || !str_starts_with(trim($config['headers']), '{{')) {
                try { WorkflowHttpHeaders::parse($config['headers'] ?? []); }
                catch (\RuntimeException $error) { $errors[] = $error->getMessage(); }
            }
            try { WorkflowHttpStatusCodes::parse($config['allowed_status_codes'] ?? null); }
            catch (\RuntimeException $error) { $errors[] = $error->getMessage(); }
            if (!in_array(strtoupper((string) ($config['method'] ?? 'GET')), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'], true)) $errors[] = 'Недопустимый HTTP-метод.';
            try {
                $format = WorkflowHttpBody::format($config);
                if ($format === 'form') WorkflowHttpBody::form($config['form_fields'] ?? []);
                if ($format === 'multipart') WorkflowHttpBody::multipart($config['multipart_fields'] ?? [], template: true);
            } catch (\RuntimeException $error) { $errors[] = $error->getMessage(); }
            foreach (($config['body_format'] ?? 'json') === 'json' ? ['headers', 'body'] : ['headers'] as $key) {
                if (is_string($config[$key] ?? null) && filled($config[$key]) && !self::expression($config[$key])) {
                    json_decode($config[$key], true);
                    if (json_last_error() !== JSON_ERROR_NONE) $errors[] = $key.': некорректный JSON.';
                }
            }
        }
        if (in_array($type, ['amocrm_link_entity', 'amocrm_unlink_entity'], true)
            && WorkflowEntityLinks::sameType($config['target_entity'] ?? null, $config['linked_entity'] ?? null)) {
            $errors[] = WorkflowEntityLinks::SAME_TYPE_ERROR;
        }
        if (in_array($type, ['condition', 'control-condition'], true) && empty($config['conditions'])) $errors[] = 'Добавьте хотя бы одно условие.';
        if ($type === 'telegram_send_message') {
            if (blank($config['credential_id'] ?? null) && blank($config['bot_token'] ?? $config['bot_token_encrypted'] ?? null)) $errors[] = 'Выберите подключение Telegram-бота.';
            if (filled($config['credential_id'] ?? null) && (!is_scalar($config['credential_id']) || !preg_match('/^[1-9]\d*$/D', (string) $config['credential_id']))) $errors[] = 'Выберите подключение из списка.';
            $errors = array_merge($errors, self::telegramButtonIssues($config['inline_buttons'] ?? []));
        }

        return array_values(array_unique($errors));
    }

    private static function telegramButtonIssues(mixed $buttons): array
    {
        if (!is_array($buttons)) {
            return ['Укажите инлайн-кнопки Telegram списком.'];
        }

        $errors = [];
        foreach (array_values($buttons) as $index => $button) {
            $number = $index + 1;
            if (!is_array($button)) {
                $errors[] = 'Проверьте настройки кнопки №'.$number.'.';
                continue;
            }

            $text = $button['text'] ?? null;
            $url = $button['url'] ?? null;
            if (!is_string($text) || trim($text) === '') {
                $errors[] = 'Укажите текст кнопки №'.$number.'.';
            }
            if (!is_string($url) || trim($url) === '') {
                $errors[] = 'Укажите ссылку для кнопки №'.$number.'.';
            } elseif (!self::expression($url) && !TelegramSendMessageAction::validButtonUrl(trim($url))) {
                $errors[] = 'Укажите корректную ссылку HTTP(S) или tg:// для кнопки №'.$number.'.';
            }
        }

        return $errors;
    }

    private static function expression(mixed $value): bool
    {
        return is_string($value) && str_contains($value, '{{') && str_contains($value, '}}');
    }
}
