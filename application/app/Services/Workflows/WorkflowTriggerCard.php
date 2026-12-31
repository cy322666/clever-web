<?php

namespace App\Services\Workflows;

final class WorkflowTriggerCard
{
    public static function entityAlias(string $action, array $item): array
    {
        if ($action !== 'note') return $item;

        // Keep the original type of a valid ID. item.id and note.id still identify the note.
        $id = $item['element_id'] ?? $item['note']['element_id'] ?? null;
        return array_replace($item, ['id' => self::numericId($id) ? $id : null]);
    }

    /** @return array{type: string, id: int}|null */
    public static function fromData(array $trigger): ?array
    {
        $entity = $trigger['entity'] ?? null;
        if (!is_string($entity)) {
            return null;
        }

        $type = WorkflowEntityLinks::type($entity);
        $alias = (array)($trigger[$entity] ?? []);
        $item = (array)($trigger['item'] ?? []) + $alias;

        if (($trigger['action'] ?? '') === 'note') {
            // Older runs can contain the note's own id in both aliases.
            $id = self::numericId($item['element_id'] ?? $trigger['note']['element_id'] ?? $item['note']['element_id'] ?? null);
        } elseif (in_array($entity, ['task', 'tasks', 'message', 'outgoing_message', 'talk'], true)) {
            // Keep each id paired with its own type, including legacy numeric element types.
            foreach (['entity', 'element'] as $key) {
                $related = $item[$key.'_type'] ?? null;
                $type = match ($related) {
                    1, '1' => 'contact',
                    2, '2' => 'lead',
                    3, '3' => 'company',
                    12, '12' => 'customer',
                    default => WorkflowEntityLinks::type($related),
                };
                $id = self::numericId($item[$key.'_id'] ?? null);
                if ($type && $id) {
                    return ['type' => $type, 'id' => $id];
                }
            }

            return null;
        } else {
            $id = self::numericId($alias['id'] ?? $item['id'] ?? $trigger['entity_id'] ?? null);
        }

        return $type && $id ? ['type' => $type, 'id' => $id] : null;
    }

    /** @return array{0: string|null, 1: int|null} */
    public static function stepTarget(array $input, array $trigger): array
    {
        $card = self::fromData($trigger);
        $entity = $input['target_entity'] ?? $input['entity'] ?? $card['type'] ?? $trigger['entity'] ?? null;
        if (!is_string($entity)) {
            return [null, null];
        }

        $id = self::numericId($input['target_entity_id'] ?? $input['entity_id'] ?? null);
        if ($id !== null) {
            return [$entity, $id];
        }

        $type = WorkflowEntityLinks::type($entity);
        if ($card && $type === $card['type']) {
            return [$type, $card['id']];
        }

        if (($trigger['action'] ?? '') === 'note' && $type === WorkflowEntityLinks::type($trigger['entity'] ?? null)) {
            return [null, null];
        }

        // A hydrated button trigger may also carry a separate contact or company.
        return [$entity, self::numericId($trigger[$entity]['id'] ?? null)];
    }

    private static function numericId(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }
}
