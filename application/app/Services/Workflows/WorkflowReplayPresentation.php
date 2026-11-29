<?php

namespace App\Services\Workflows;

use App\Services\Workflows\Testing\WorkflowReportSanitizer;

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

        $result['replay_output_count'] = WorkflowExecutionStats::entities($result);
        unset($result['output'], $result['display_output'], $result['display_input'], $result['display_responses'], $result['error'], $result['explanation']);

        return $result;
    }
}
