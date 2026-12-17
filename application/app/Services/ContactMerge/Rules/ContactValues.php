<?php

namespace App\Services\ContactMerge\Rules;

use App\Services\amoCRM\Models\Contacts;

final class ContactValues
{
    public static function fieldKey(array $field): string
    {
        return match ($field['field_code'] ?? null) {
            'PHONE' => 'phone',
            'EMAIL' => 'email',
            default => 'cf:'.(int) ($field['field_id'] ?? 0),
        };
    }

    /** All actual values, including every entry of a multivalue field. */
    public static function comparable(array $contact, string $key): array
    {
        if (in_array($key, ['name', 'first_name', 'last_name'], true)) {
            $text = self::normalize($key, $contact[$key] ?? null);

            return $text === null ? [] : [$text];
        }

        $values = [];
        foreach ($contact['custom_fields_values'] ?? [] as $field) {
            $kind = self::fieldKey($field);
            if ($kind !== $key && 'cf:'.($field['field_id'] ?? 0) !== $key) {
                continue;
            }
            $address = [];
            foreach ($field['values'] ?? [] as $entry) {
                $value = self::normalize($kind, $entry['value'] ?? null);
                if ($value !== null) {
                    if (($field['field_type'] ?? null) === 'smart_address') {
                        $address[$entry['enum_code'] ?? $entry['enum_id'] ?? ''][] = $value;
                    } else {
                        $values[] = $value;
                    }
                }
            }
            // A city or postcode alone cannot establish equality of two different addresses.
            if ($address !== []) {
                $values[] = self::normalize($key, $address);
            }
        }

        return array_values(array_unique($values));
    }

    public static function normalize(string $field, mixed $value): ?string
    {
        if (is_array($value)) {
            return $value === [] ? null : 'json:'.json_encode(self::sortKeys($value), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if (! is_scalar($value)) {
            return null;
        }
        $text = trim(is_bool($value) ? ($value ? '1' : '0') : (string) $value);
        if ($text === '') {
            return null;
        }

        return match ($field) {
            'phone' => self::phone($text),
            'email' => preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/uD', $text) ? mb_strtolower($text) : null,
            default => mb_strtolower($text),
        };
    }

    private static function phone(string $text): ?string
    {
        // Reject extensions and multiple numbers in one string instead of concatenating digits.
        if (! preg_match('/^\+?[\d\s().-]+$/uD', $text)) {
            return null;
        }
        $digits = Contacts::clearPhone($text) ?? '';
        if (str_starts_with($digits, '00') && ! str_starts_with($text, '+')) {
            $digits = substr($digits, 2);
        } elseif (! str_starts_with($text, '+')) {
            if (strlen($digits) === 10) {
                $digits = '7'.$digits;
            } elseif (strlen($digits) === 11 && $digits[0] === '8') {
                $digits = '7'.substr($digits, 1);
            }
        }

        return preg_match('/^[1-9]\d{6,14}$/D', $digits) ? $digits : null;
    }

    public static function filled(mixed $value): bool
    {
        return $value !== null && $value !== [] && (! is_string($value) || trim($value) !== '');
    }

    private static function sortKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = self::sortKeys($item);
            }
        }

        return $value;
    }
}
