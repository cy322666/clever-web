<?php

namespace App\Services\ContactMerge\Rules;

final class ContactMergePlan
{
    /** At equal rank, prefer the oldest card, then the lowest ID. */
    public static function ordered(array $a, array $b, string $strategy): array
    {
        $rank = static function (array $contact) use ($strategy): array {
            $created = (int) ($contact['created_at'] ?? 0);

            return [
                match ($strategy) {
                    'newest' => -$created,
                    'with_leads' => empty($contact['_embedded']['leads']) ? 1 : 0,
                    'most_filled' => -self::filledCount($contact),
                    default => 0,
                },
                $created > 0 ? $created : PHP_INT_MAX,
                (int) $contact['id'],
            ];
        };

        return $rank($a) <= $rank($b) ? [$a, $b] : [$b, $a];
    }

    public static function combine(array $primary, array $secondary, array $settings): array
    {
        $result = $primary;
        $strategies = $settings['field_priority'];
        foreach (['name', 'first_name', 'last_name', 'responsible_user_id'] as $key) {
            $strategy = $key === 'responsible_user_id' ? $settings['responsible'] : ($strategies[$key] ?? 'primary');
            [$first, $second] = self::prefer($primary, $secondary, $strategy);
            $candidate = $first[$key] ?? null;
            if (! ContactValues::filled($candidate) || ($key === 'responsible_user_id' && (int) $candidate <= 0)) {
                $candidate = $second[$key] ?? null;
            }
            if (ContactValues::filled($candidate)) {
                $result[$key] = $candidate;
            }
        }

        $a = self::fields($primary);
        $b = self::fields($secondary);
        $result['custom_fields_values'] = [];
        foreach ($a + $b as $key => $field) {
            $strategy = $strategies[$key] ?? $strategies['cf:'.($field['field_id'] ?? 0)] ?? 'primary';
            [$preferred] = self::prefer($primary, $secondary, $strategy);
            $primaryFirst = $preferred['id'] === $primary['id'];
            $first = $primaryFirst ? ($a[$key] ?? []) : ($b[$key] ?? []);
            $second = $primaryFirst ? ($b[$key] ?? []) : ($a[$key] ?? []);
            $firstValues = self::entries($first);
            $secondValues = self::entries($second);
            $field['values'] = in_array($key, ['phone', 'email'], true)
                ? self::unionValues($key, array_merge($firstValues, $secondValues))
                : ($firstValues ?: $secondValues);
            if ($field['values'] !== []) {
                $result['custom_fields_values'][] = $field;
            }
        }

        $result['_embedded']['tags'] = self::tags(
            $primary['_embedded']['tags'] ?? [],
            $secondary['_embedded']['tags'] ?? [],
        );

        return $result;
    }

    private static function prefer(array $primary, array $secondary, string $strategy): array
    {
        return match ($strategy) {
            'secondary' => [$secondary, $primary],
            'oldest', 'newest' => self::ordered($primary, $secondary, $strategy),
            default => [$primary, $secondary],
        };
    }

    private static function filledCount(array $contact): int
    {
        $count = 0;
        foreach (['name', 'first_name', 'last_name'] as $key) {
            $count += (int) ContactValues::filled($contact[$key] ?? null);
        }
        foreach ($contact['custom_fields_values'] ?? [] as $field) {
            $count += (int) (self::entries($field) !== []);
        }

        return $count;
    }

    private static function fields(array $contact): array
    {
        $fields = [];
        foreach ($contact['custom_fields_values'] ?? [] as $field) {
            $fields[ContactValues::fieldKey($field)] = $field;
        }

        return $fields;
    }

    private static function entries(array $field): array
    {
        return array_values(array_filter(
            $field['values'] ?? [],
            static fn (array $entry) => ContactValues::filled($entry['value'] ?? null),
        ));
    }

    private static function unionValues(string $kind, array $entries): array
    {
        $byValue = [];
        foreach ($entries as $entry) {
            $key = ContactValues::normalize($kind, $entry['value']);
            // Preserve unparseable values in the resulting card, including extensions.
            $key ??= 'raw:'.json_encode($entry['value'], JSON_THROW_ON_ERROR);
            $byValue[$key] ??= $entry;
        }

        return array_values($byValue);
    }

    private static function tags(array $a, array $b): array
    {
        $tags = [];
        $ids = [];
        $names = [];
        foreach (array_merge($a, $b) as $tag) {
            $id = (int) ($tag['id'] ?? 0);
            $name = mb_strtolower(trim($tag['name'] ?? ''));
            if (($id <= 0 && $name === '') || isset($ids[$id]) || isset($names[$name])) {
                continue;
            }
            $tags[] = $tag;
            if ($id > 0) {
                $ids[$id] = true;
            }
            if ($name !== '') {
                $names[$name] = true;
            }
        }

        return $tags;
    }
}
