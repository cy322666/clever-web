<?php

namespace App\Services\amoCRM\Models;

use Illuminate\Support\Facades\Log;
use Ufee\Amo\Models\Contact;

class CustomFields
{
    public static function set($entity, string $fieldName, mixed $value): void
    {
        if ($value === null || $value === '' || $value === []) {
            return;
        }

        try {
            self::assign($entity->cf($fieldName), $value);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . ' ' . $e->getMessage() . ' field_name: ' . $fieldName);
        }
    }

    public static function setById(Contact $contact, int $fieldId, mixed $value): void
    {
        $field = $contact->cf()->byId($fieldId);
        if (!$field) {
            throw new \RuntimeException("Поле контакта amoCRM №{$fieldId} не найдено. Обновите поля и проверьте настройки импорта.");
        }

        self::assign($field, $value);
    }

    private static function assign(object $field, mixed $value): void
    {
        if (is_array($value) && method_exists($field, 'setValues')) {
            $field->setValues($value);
        } elseif (is_string($value) && method_exists($field, 'setDate')) {
            $field->setDate($value);
        } elseif (is_int($value) && method_exists($field, 'setTimestamp')) {
            $field->setTimestamp($value);
        } else {
            $field->setValue($value);
        }
    }
}
