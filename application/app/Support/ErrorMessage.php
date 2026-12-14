<?php

namespace App\Support;

use App\Services\Integrations\IntegrationErrorDiagnostic;
use Illuminate\Support\Facades\Lang;

final class ErrorMessage
{
    public static function forDisplay(mixed $message, ?int $status = null): string
    {
        $message = is_string($message) ? trim($message) : '';
        $known = Lang::get('errors.messages', [], 'ru');

        if (isset($known[$message])) {
            return $known[$message];
        }

        foreach (Lang::get('errors.patterns', [], 'ru') as $pattern => $translation) {
            if (preg_match($pattern, $message)) {
                return preg_replace($pattern, $translation, $message);
            }
        }

        if (preg_match('~^(?:[\w/.]+[\s:-]+){0,4}[«„"\']?\p{Cyrillic}~u', $message)) {
            return $message;
        }

        if (preg_match('~^(?:(?<service>amoCRM|YClients|SQNS|Telegram)[^\n]{0,140}?(?:returned |HTTP )|HTTP(?:/[\d.]+| request returned status code)?\s+|Invalid (?:API response \(non JSON\), code: |response code: )|(?:Client|Server) error: [^\n]{0,240}?resulted in a `)(?<code>[1-5]\d{2})\b~iu', $message, $match, PREG_UNMATCHED_AS_NULL)) {
            $code = (int) $match['code'];
            $external = Lang::get('errors.external', [], 'ru');
            $prefix = $match['service'] !== null ? $match['service'].'. ' : '';

            return $prefix.($external[$code] ?? 'Внешний сервис отклонил запрос.').' (HTTP '.$code.')';
        }

        if (preg_match('~(?:cURL error 28\b|\b(?:connection|request|operation) timed out\b)~i', $message)) {
            return 'Внешний сервис не ответил вовремя. Попробуйте ещё раз.';
        }

        if (preg_match('~(?:cURL error (?:6|7)\b|\bconnection refused\b|\bcould not resolve host\b)~i', $message)) {
            return 'Не удалось связаться с внешним сервисом. Проверьте подключение.';
        }

        if ($message !== '' && ($diagnostic = IntegrationErrorDiagnostic::summary($message))) {
            return $diagnostic;
        }

        $statuses = Lang::get('errors.http', [], 'ru');

        return $statuses[$status] ?? $statuses[500];
    }
}
