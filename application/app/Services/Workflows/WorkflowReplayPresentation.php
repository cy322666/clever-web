<?php

namespace App\Services\Workflows;

use App\Services\Workflows\Testing\WorkflowReportSanitizer;
use Illuminate\Support\Carbon;

final class WorkflowReplayPresentation
{
    public static function amoWebhookBodies(array $definition, array $input, string $startId, bool $recordedOnly): array
    {
        $bodies = [];
        foreach (WorkflowStartNodes::all($definition) as $id => $start) {
            if (str_starts_with($start['type'] ?? '', 'amocrm-')) {
                $bodies[$id] = null;
            }
        }

        if (array_key_exists($startId, $bodies) || ($recordedOnly && ($input['source'] ?? null) === 'amocrm')) {
            $payload = $input['payload'] ?? $input['body'] ?? null;
            $bodies[$startId] = is_array($payload) ? WorkflowReportSanitizer::sanitize($payload) : null;
        }

        return $bodies;
    }

    public static function substitutions(array $input): array
    {
        $resolved = $input['_resolved_input'] ?? null;
        if (! is_array($resolved)) {
            return [];
        }

        unset($input['_resolved_input'], $input['_node_id'], $input['_loop_iteration']);

        return self::matchExpressions($input, $resolved, WorkflowReportSanitizer::sanitize($resolved));
    }

    private static function matchExpressions(array $input, array $resolved, array $safe, string $prefix = ''): array
    {
        $values = [];
        foreach ($input as $key => $value) {
            if (! array_key_exists($key, $resolved)) {
                continue;
            }
            $path = $prefix.$key;
            if (is_array($value) && is_array($resolved[$key])) {
                $values += self::matchExpressions($value, $resolved[$key], $safe[$key], $path.'.');
            } elseif (is_string($value) && preg_match('/\{\{.*?\}\}/s', $value) && $value !== $resolved[$key]) {
                $values[$path] = $safe[$key];
            }
        }

        return $values;
    }

    public static function presentResult(array $result): array
    {
        if (($result['type'] ?? null) !== 'telegram_send_message') {
            return $result;
        }

        $result['replay_summary'] = self::telegramSummary($result);
        $result['replay_output_count'] = WorkflowExecutionStats::entities($result);
        unset($result['output'], $result['display_output'], $result['display_input'], $result['display_responses'], $result['error'], $result['explanation']);

        return $result;
    }

    private static function telegramSummary(array $result): array
    {
        $output = $result['output'] ?? [];
        $status = $result['status'] ?? '';
        $error = $result['error'] ?? '';

        if (in_array($status, ['error', 'failed', 'timed_out'], true)) {
            if ($status === 'timed_out' || str_starts_with($error, 'Telegram не подтвердил отправку')) {
                return ['title' => 'Отправка не подтверждена', 'tone' => 'error', 'note' => 'Проверьте чат перед повтором.'];
            }
            $note = match (true) {
                str_contains($error, 'Чат не найден') => 'Проверьте ID чата и добавьте бота.',
                str_contains($error, 'Пользователь заблокировал бота') => 'Получатель заблокировал бота.',
                str_contains($error, 'Бот не добавлен'), str_contains($error, 'У бота нет права') => 'Проверьте, что бот добавлен в чат и может писать.',
                default => 'Проверьте подключение Telegram и настройки сообщения.',
            };

            return ['title' => 'Не удалось отправить сообщение', 'tone' => 'error', 'note' => $note];
        }

        $simulation = ($output['dry_run'] ?? false) === true || $status === 'simulated';
        $sent = in_array($status, ['completed', 'success'], true)
            && filter_var($output['message_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;

        if (! $simulation && ! $sent) {
            return ['title' => $status === 'skipped' ? 'Нода пропущена' : 'Подтверждение отправки не сохранено', 'tone' => 'neutral'];
        }

        $chat = $output['chat'] ?? [];
        $recipient = $chat['title'] ?? (isset($chat['username']) ? '@'.$chat['username'] : ($chat['id'] ?? $output['chat_id'] ?? null));
        $date = $output['date'] ?? null;

        return WorkflowReportSanitizer::sanitize([
            'title' => $simulation ? 'Симуляция: сообщение не отправлялось' : 'Сообщение отправлено',
            'tone' => $simulation ? 'neutral' : 'success',
            'text' => is_string($output['text'] ?? null) ? $output['text'] : null,
            'chat' => is_scalar($recipient) ? (string) $recipient : null,
            'time' => ! $simulation && is_int($date) && $date > 0 ? Carbon::createFromTimestamp($date, 'Europe/Moscow')->format('d.m.Y H:i:s') : null,
        ]);
    }
}
