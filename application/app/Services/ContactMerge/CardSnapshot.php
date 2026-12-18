<?php

namespace App\Services\ContactMerge;

use App\Services\ContactMerge\Rules\ContactValues;
use Illuminate\Support\Arr;

final class CardSnapshot
{
    /** Compare user-editable values, ignoring HAL links, API ordering and housekeeping timestamps. */
    public static function values(array $card): array
    {
        $values = Arr::only($card, ['id', 'name', 'first_name', 'last_name', 'responsible_user_id', 'group_id']);
        foreach ($card['custom_fields_values'] ?? [] as $field) {
            $entries = [];
            foreach ($field['values'] ?? [] as $entry) {
                $value = $entry['value'];
                $kind = ContactValues::fieldKey($field);
                if (in_array($kind, ['phone', 'email'], true)) {
                    $value = ContactValues::normalize($kind, $value) ?? $value;
                }
                $entries[] = [$value, $entry['enum_id'] ?? $entry['enum_code'] ?? null];
            }
            sort($entries);
            $values['cf:'.$field['field_id']] = $entries;
        }
        foreach (['tags', 'companies', 'leads'] as $type) {
            $ids = array_column($card['_embedded'][$type] ?? [], 'id');
            sort($ids);
            $values[$type] = $ids;
        }
        ksort($values);

        return $values;
    }

    public static function expected(array $planned, array $other): array
    {
        // Verify the union of both snapshots independently of the submitted form.
        foreach (['companies', 'leads'] as $type) {
            $planned['_embedded'][$type] = collect(array_merge($planned['_embedded'][$type] ?? [],
                $other['_embedded'][$type] ?? []))->unique('id')->values()->all();
        }

        return self::values($planned);
    }
}
