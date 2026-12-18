<?php

namespace App\Services\ContactMerge\Api;

use DomainException;

/** Selects wire values offered by amoCRM for this pair. Never invents a custom field encoding. */
final class ComparedContactValues
{
    private const SYSTEM_FIELDS = [
        'NAME' => 'name',
        'FIRST_NAME' => 'first_name',
        'LAST_NAME' => 'last_name',
        'MAIN_USER_ID' => 'responsible_user_id',
    ];

    public function resultElement(array $comparison, array $plan): array
    {
        $primary = (int) ($plan['primary_id'] ?? 0);
        $other = (int) ($plan['secondary_id'] ?? 0);
        $contact = $plan['contact'] ?? [];
        if ($primary <= 0 || $other <= 0 || $primary === $other || (int) ($contact['id'] ?? 0) !== $primary) {
            throw new DomainException('План склейки не соответствует основной карточке.');
        }

        $result = ['ID' => $primary];
        foreach ($comparison as $key => $sources) {
            if (array_diff(array_keys($sources), [$primary, $other])) {
                throw new DomainException('Данные сравнения относятся к другой паре.');
            }
            if ($key === 'LEADS') {
                // Checked below even if amoCRM omitted this field or one of its sources.
                continue;
            }
            $offered = $this->values($sources);
            if ($offered === []) {
                continue;
            }
            if (isset(self::SYSTEM_FIELDS[$key])) {
                $selected = $contact[self::SYSTEM_FIELDS[$key]] ?? null;
                $result[$key] = $this->select($key, $offered, [$selected]);
            } elseif ($key === 'DATE_CREATE') {
                $dates = $this->values([$sources[$primary] ?? []]);
                if (count($dates) !== 1 || ! is_scalar($dates[0])) {
                    throw $this->unsupported($key);
                }
                $result[$key] = $dates[0];
            } elseif ($key === 'TAGS') {
                $tags = [];
                foreach ($contact['_embedded']['tags'] ?? [] as $tag) {
                    $tags[] = $this->select($key, $offered, [$tag['id'] ?? null, $tag['name'] ?? null]);
                }
                if (! $tags) {
                    throw $this->unsupported($key);
                }
                $result[$key] = $tags;
            } elseif (! preg_match('/^cfv_[1-9][0-9]*$/D', $key)) {
                throw $this->unsupported($key);
            }
        }

        $leads = [];
        foreach ([$primary, $other] as $id) {
            $links = $plan['leads_by_contact'][$id] ?? [];
            $leads += $this->verifiedLeads($comparison['LEADS'][$id] ?? [], $links);
        }
        if ($leads) {
            $result['LEADS'] = array_keys($leads);
        }

        foreach ($contact['custom_fields_values'] ?? [] as $field) {
            $id = (int) ($field['field_id'] ?? 0);
            $key = 'cfv_'.$id;
            $offered = $this->values($comparison[$key] ?? []);
            $list = in_array($field['field_type'] ?? null, ['multitext', 'multiselect', 'smart_address'], true)
                || in_array($field['field_code'] ?? null, ['PHONE', 'EMAIL'], true);
            $values = [];
            foreach ($field['values'] as $entry) {
                $values[] = $this->customValue($key, $field, $entry, $offered);
            }
            if ($values) {
                $result['cfv'][$id] = $list || count($values) > 1 ? $values : $values[0];
            }
        }

        // A comparison may reveal a field hidden or changed since the v4 snapshots.
        foreach ($comparison as $key => $sources) {
            if (preg_match('/^cfv_([1-9][0-9]*)$/D', $key, $matches)
                && $this->values($sources) && ! isset($result['cfv'][(int) $matches[1]])) {
                throw $this->unsupported($key);
            }
        }
        if (empty($result['NAME']) && empty($result['FIRST_NAME']) && empty($result['LAST_NAME'])) {
            throw $this->unsupported('NAME');
        }
        if (! empty($contact['responsible_user_id']) && ! isset($result['MAIN_USER_ID'])) {
            throw $this->unsupported('MAIN_USER_ID');
        }
        if (! empty($contact['_embedded']['tags']) && ! isset($result['TAGS'])) {
            throw $this->unsupported('TAGS');
        }

        return $result;
    }

    /** The comparison maps lead IDs to display data. Only send IDs confirmed by the same v4 contact. */
    private function verifiedLeads(array $source, array $links): array
    {
        $expected = [];
        foreach ($links as $link) {
            $id = $link['id'] ?? null;
            if (! is_int($id) || $id < 1) {
                throw $this->unsupported('LEADS');
            }
            $expected[$id] = true;
        }

        $verified = [];
        foreach ($this->values([$source]) as $map) {
            if (! is_array($map)) {
                throw $this->unsupported('LEADS');
            }
            foreach ($map as $id => $details) {
                if (! isset($expected[$id]) || ! is_array($details)) {
                    throw $this->unsupported('LEADS');
                }
                $verified[$id] = true;
            }
        }
        if (count($verified) !== count($expected)) {
            throw $this->unsupported('LEADS');
        }

        return $verified;
    }

    private function values(array $sources): array
    {
        $offered = [];
        foreach ($sources as $source) {
            foreach ($source['values'] ?? [] as $item) {
                if (isset($item['value']) && $item['value'] !== '' && $item['value'] !== []) {
                    $offered[] = $item['value'];
                }
            }
        }

        return $offered;
    }

    private function customValue(string $key, array $field, array $entry, array $offered): mixed
    {
        $value = $entry['value'];
        $isMultitext = ($field['field_type'] ?? null) === 'multitext'
            || in_array($field['field_code'] ?? null, ['PHONE', 'EMAIL'], true);
        if (! $isMultitext) {
            // An enum ID is a possible wire value only for a field whose values are choices.
            $choices = in_array($field['field_type'] ?? null, ['select', 'multiselect', 'radiobutton'], true)
                ? [$entry['enum_id'] ?? null, $value]
                : [$value];

            return $this->select($key, $offered, $choices);
        }

        foreach ($offered as $wire) {
            if (! is_string($wire)) {
                continue;
            }
            $decoded = json_decode($wire, true);
            if (! is_array($decoded) || ! array_key_exists('VALUE', $decoded) || $decoded['VALUE'] !== $value) {
                continue;
            }
            if (isset($entry['enum_code']) && ($decoded['DESCRIPTION'] ?? null) !== $entry['enum_code']) {
                continue;
            }

            return $wire;
        }

        throw $this->unsupported($key);
    }

    private function select(string $key, array $offered, array $candidates): mixed
    {
        foreach ($candidates as $candidate) {
            if (! is_scalar($candidate)) {
                continue;
            }
            foreach ($offered as $wire) {
                if (is_scalar($wire) && (string) $wire === (string) $candidate) {
                    return $wire;
                }
            }
        }

        throw $this->unsupported($key);
    }

    private function unsupported(string $key): UnsupportedMergeField
    {
        return new UnsupportedMergeField($key);
    }
}
