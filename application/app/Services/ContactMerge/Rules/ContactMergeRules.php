<?php

namespace App\Services\ContactMerge\Rules;

use DomainException;
use InvalidArgumentException;

final class ContactMergeRules
{
    private const PRIORITIES = ['primary', 'secondary', 'oldest', 'newest'];

    private array $settings;

    public static function defaults(): array
    {
        return [
            'groups' => [['phone'], ['email']],
            'exclude_tags' => [],
            'exclude_phones' => [],
            'exclude_fields' => [],
            'primary' => 'oldest',
            'responsible' => 'primary',
            'field_priority' => [],
        ];
    }

    public function __construct(array $settings = [])
    {
        $this->settings = array_replace(self::defaults(), array_intersect_key($settings, self::defaults()));
        $this->validate();
    }

    /** Candidate keys only. Every potential pair must also pass matchReasons(). */
    public function indexKeys(array $contact): array
    {
        if ($this->excluded($contact)) {
            return [];
        }
        $fields = array_unique(array_merge(...$this->settings['groups']));
        $keys = [];
        foreach ($fields as $field) {
            foreach (ContactValues::comparable($contact, $field) as $value) {
                $keys[] = hash('sha256', $field."\0".$value);
            }
        }

        return $keys;
    }

    public function matchReasons(array $a, array $b): array
    {
        if ($this->excluded($a) || $this->excluded($b) || (int) $a['id'] === (int) $b['id']
            || (int) ($a['account_id'] ?? 0) !== (int) ($b['account_id'] ?? 0)) {
            return [];
        }

        $reasons = [];
        foreach ($this->settings['groups'] as $group) {
            foreach ($group as $field) {
                if (! array_intersect(ContactValues::comparable($a, $field), ContactValues::comparable($b, $field))) {
                    continue 2;
                }
            }
            array_push($reasons, ...$group);
        }

        return array_values(array_unique($reasons));
    }

    public function plan(array $a, array $b): array
    {
        $reasons = $this->matchReasons($a, $b);
        if ($reasons === []) {
            throw new DomainException('Контакты не подходят под правила склейки.');
        }
        [$primary, $secondary] = ContactMergePlan::ordered($a, $b, $this->settings['primary']);

        return [
            'primary_id' => (int) $primary['id'],
            'secondary_id' => (int) $secondary['id'],
            'leads_by_contact' => [
                $primary['id'] => $primary['_embedded']['leads'] ?? [],
                $secondary['id'] => $secondary['_embedded']['leads'] ?? [],
            ],
            'contact' => ContactMergePlan::combine($primary, $secondary, $this->settings),
            'reasons' => $reasons,
        ];
    }

    private function excluded(array $contact): bool
    {
        if ((int) ($contact['id'] ?? 0) <= 0 || ($contact['is_deleted'] ?? false)) {
            return true;
        }

        $excludedTags = array_map(fn ($tag) => mb_strtolower(trim((string) $tag)), $this->settings['exclude_tags']);
        foreach ($contact['_embedded']['tags'] ?? [] as $tag) {
            if (in_array((string) ($tag['id'] ?? ''), $excludedTags, true)
                || in_array(mb_strtolower(trim($tag['name'] ?? '')), $excludedTags, true)) {
                return true;
            }
        }

        $exclusions = $this->settings['exclude_fields'];
        $exclusions['phone'] = array_merge($exclusions['phone'] ?? [], $this->settings['exclude_phones']);
        foreach ($exclusions as $field => $values) {
            if ($values === []) {
                continue;
            }
            $kind = $field;
            if (str_starts_with($field, 'cf:')) {
                foreach ($contact['custom_fields_values'] ?? [] as $custom) {
                    if ('cf:'.($custom['field_id'] ?? 0) === $field) {
                        $kind = ContactValues::fieldKey($custom);
                        break;
                    }
                }
            }
            $normalized = array_map(fn ($v) => ContactValues::normalize($kind, $v), $values);
            if (array_intersect(ContactValues::comparable($contact, $field), $normalized)) {
                return true;
            }
        }

        return false;
    }

    private function validate(): void
    {
        $settings = $this->settings;
        if (! in_array($settings['primary'], ['oldest', 'newest', 'with_leads', 'most_filled'], true)
            || ! in_array($settings['responsible'], self::PRIORITIES, true)) {
            throw new InvalidArgumentException('Неизвестное правило выбора карточки или ответственного.');
        }

        if (! is_array($settings['groups']) || ! array_is_list($settings['groups']) || ! $settings['groups']) {
            throw new InvalidArgumentException('Добавьте хотя бы одну группу условий.');
        }
        foreach ($settings['groups'] as $group) {
            if (! is_array($group) || ! array_is_list($group) || ! $group) {
                throw new InvalidArgumentException('В каждой группе должно быть условие.');
            }
            foreach ($group as $field) {
                self::validateField($field);
            }
        }

        foreach (['exclude_phones', 'exclude_tags'] as $key) {
            self::validateList($settings[$key]);
        }
        foreach ($settings['exclude_phones'] as $phone) {
            if (ContactValues::normalize('phone', $phone) === null) {
                throw new InvalidArgumentException('Проверьте формат номера в исключениях.');
            }
        }
        if (! is_array($settings['exclude_fields']) || ! is_array($settings['field_priority'])) {
            throw new InvalidArgumentException('Проверьте настройки полей.');
        }
        foreach ($settings['exclude_fields'] as $field => $values) {
            self::validateField($field);
            self::validateList($values);
        }
        foreach ($settings['field_priority'] as $field => $priority) {
            self::validateField($field);
            if (! in_array($priority, self::PRIORITIES, true)) {
                throw new InvalidArgumentException('Неизвестный приоритет значения поля.');
            }
        }
    }

    private static function validateField(mixed $field): void
    {
        if (! is_string($field) || ! preg_match('/^(?:phone|email|name|first_name|last_name|cf:[1-9]\d*)$/D', $field)) {
            throw new InvalidArgumentException('Укажите поле контакта или идентификатор в формате cf:123.');
        }
    }

    private static function validateList(mixed $list): void
    {
        if (! is_array($list) || ! array_is_list($list)) {
            throw new InvalidArgumentException('Значения исключений должны быть списком.');
        }
        foreach ($list as $value) {
            if ((! is_string($value) && ! is_int($value)) || trim((string) $value) === '') {
                throw new InvalidArgumentException('Укажите непустые значения исключений.');
            }
        }
    }
}
