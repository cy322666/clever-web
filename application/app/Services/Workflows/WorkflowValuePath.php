<?php

namespace App\Services\Workflows;

/** Read-only selectors; expression paths never execute PHP or JavaScript. */
final class WorkflowValuePath
{
    /** Keep a quoted JSON property such as ["client.id"] distinct from .client.id. */
    public static function segments(string $path): array
    {
        $path = trim($path, '.');
        if ($path === '') return [];
        if (!str_contains($path, '[')) return explode('.', $path);

        $pattern = <<<'REGEX'
~\.|(\[(?:\d+|"(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*')\])~
REGEX;
        $parts = preg_split($pattern, $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        foreach ($parts as &$part) {
            if (!str_starts_with($part, '[') || !str_ends_with($part, ']')) continue;
            $key = substr($part, 1, -1);
            if (ctype_digit($key)) $part = $key;
            elseif (str_starts_with($key, '"')) $part = json_decode($key, true) ?? $part;
            elseif (str_starts_with($key, "'")) $part = strtr(substr($key, 1, -1), ["\\'" => "'", "\\\\" => "\\"]);
        }
        unset($part);
        return $parts;
    }

    public static function get(mixed $value, string|array $path, mixed $default = null): mixed
    {
        foreach (is_array($path) ? $path : self::segments($path) as $part) {
            if (is_array($value) && array_key_exists($part, $value)) {
                $value = $value[$part];
            } elseif (in_array($part, ['first', 'first()', 'last', 'last()'], true) && is_array($value)) {
                if ($value === []) return $default;
                // A single unwrapped entity is already its first/last item.
                if (array_is_list($value)) $value = $value[str_starts_with($part, 'first') ? 0 : array_key_last($value)];
            } else {
                return $default;
            }
        }
        return $value;
    }
}
