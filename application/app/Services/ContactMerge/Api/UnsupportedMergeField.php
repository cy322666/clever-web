<?php

namespace App\Services\ContactMerge\Api;

use DomainException;

final class UnsupportedMergeField extends DomainException
{
    public function __construct(string $key)
    {
        $message = match (true) {
            $key === 'LEADS' => 'Склейка остановлена до отправки. При сверке не совпали данные о связанных сделках.',
            in_array($key, ['NAME', 'FIRST_NAME', 'LAST_NAME', 'MAIN_USER_ID', 'DATE_CREATE', 'TAGS', 'COMPANY'], true),
            preg_match('/\Acfv_[1-9][0-9]{0,18}\z/', $key) === 1 => "Склейка остановлена до отправки. Не удалось сверить поле {$key} с данными amoCRM.",
            default => 'Склейка остановлена до отправки. Не удалось сверить поле с данными amoCRM.',
        };

        parent::__construct($message);
    }
}
