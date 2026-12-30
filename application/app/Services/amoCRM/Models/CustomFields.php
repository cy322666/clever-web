<?php

namespace App\Services\amoCRM\Models;

use Illuminate\Support\Facades\Log;
use Ufee\Amo\Base\Models\CustomField\EmailField;
use Ufee\Amo\Base\Models\CustomField\PhoneField;
use Ufee\Amo\Base\Models\CustomField\RadioButtonField;
use Ufee\Amo\Models\Company;
use Ufee\Amo\Models\Contact;
use Ufee\Amo\Models\Lead;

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

    public static function setById(Contact|Lead|Company $entity, int $fieldId, mixed $value): void
    {
        $field = $entity->cf()->byId($fieldId);
        if (!$field) {
            throw new \RuntimeException("Поле amoCRM №{$fieldId} не найдено. Обновите поля и проверьте настройки импорта.");
        }

        try {
            if ($field instanceof PhoneField || $field instanceof EmailField) {
                foreach ((array) $value as $item) {
                    $field->setValue($item);
                }
                return;
            }
            if (is_array($value) && !method_exists($field, 'setValues')) {
                throw new \RuntimeException('Поле не поддерживает несколько значений.');
            }
            if ($field instanceof RadioButtonField) {
                $enum = array_search($value, (array) $field->field->enums, true);
                if ($enum === false) {
                    throw new \RuntimeException('Вариант переключателя не найден.');
                }
                $value = (int) $enum;
            }
            self::assign($field, $value);
        } catch (\Throwable $error) {
            throw new \RuntimeException("Не удалось заполнить поле «{$field->name}» (№{$fieldId}). Проверьте тип и значение.", 0, $error);
        }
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
