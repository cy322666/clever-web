<?php

namespace App\Support;

final class ApiRequestPath
{
    public const SIGNED_WEBHOOKS = [
        'workflows.webhook' => '/api/workflows/webhook/',
        'amocrm.workflows.hook' => '/api/amocrm/workflows/hook/',
        'finder.hook' => '/api/finder/hook/',
        'sqns.hook' => '/api/sqns/hook/',
    ];

    public static function redact(string $path): string
    {
        $decoded = rawurldecode($path);

        foreach (self::SIGNED_WEBHOOKS as $prefix) {
            if (! str_starts_with($decoded, $prefix)) {
                continue;
            }

            [$owner, $secret] = array_pad(explode('/', substr($decoded, strlen($prefix)), 2), 2, null);

            if ($owner !== '' && $secret !== null && $secret !== '') {
                return $prefix.rawurlencode($owner).'/[redacted]';
            }
        }

        return $path;
    }
}
