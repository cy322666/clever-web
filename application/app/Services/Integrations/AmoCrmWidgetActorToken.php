<?php

namespace App\Services\Integrations;

use App\Models\Core\Account;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class AmoCrmWidgetActorToken
{
    private const CLOCK_SKEW = 30;

    public function claims(Request $request, string $widget): ?array
    {
        $tokens = $request->headers->all('x-auth-token');
        if (count($tokens) !== 1) {
            return null;
        }

        $token = $tokens[0];
        $oauth = config('services.amocrm.widgets.'.$widget, []);
        $secret = $oauth['client_secret'] ?? '';
        $clientId = $oauth['client_id'] ?? '';
        $audience = $this->origin((string) ($oauth['redirect_uri'] ?? ''), allowPath: true);
        if (!$secret || !$clientId || !$audience || strlen($token) > 4096
            || !preg_match('/\A([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})\z/', $token, $parts)) {
            return null;
        }

        [, $header, $payload, $signature] = $parts;
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $header.'.'.$payload, $secret, true)), '+/', '-_'), '=');
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        $header = $this->decode($header);
        $claim = $this->decode($payload);
        if (($header['alg'] ?? null) !== 'HS256' || isset($header['crit']) || !$claim) {
            return null;
        }

        foreach (['iss', 'aud', 'client_uuid', 'jti'] as $key) {
            if (!is_string($claim[$key] ?? null)) {
                return null;
            }
        }
        foreach (['account_id', 'user_id', 'iat', 'nbf', 'exp'] as $key) {
            if (!is_int($claim[$key] ?? null) || $claim[$key] < 1) {
                return null;
            }
        }

        $now = now()->timestamp;
        if (!hash_equals($clientId, $claim['client_uuid']) || $this->origin($claim['aud']) !== $audience
            || !Str::isUuid($claim['jti']) || $claim['iat'] > $now + self::CLOCK_SKEW
            || $claim['nbf'] > $now + self::CLOCK_SKEW || $claim['exp'] <= $now - self::CLOCK_SKEW
            || $claim['exp'] <= max($claim['iat'], $claim['nbf'])) {
            return null;
        }

        return $claim;
    }

    public function issuedForAccount(array $claim, Account $account): bool
    {
        $subdomain = trim((string) $account->subdomain);
        $zone = trim((string) ($account->zone ?: 'ru'));
        $domain = str_contains($zone, '.') ? $zone : 'amocrm.'.$zone;
        $expectedIssuer = 'https://'.$subdomain.'.'.$domain;
        return $subdomain !== '' && $this->origin($claim['iss']) === strtolower($expectedIssuer);
    }

    private function decode(string $segment): ?array
    {
        $data = base64_decode(strtr($segment, '-_', '+/'), true);
        $json = $data !== false ? json_decode($data, true, 8) : null;

        return is_array($json) ? $json : null;
    }

    private function origin(string $url, bool $allowPath = false): ?string
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (!$allowPath && (isset($parts['query']) || !in_array($parts['path'] ?? '', ['', '/'], true)))) {
            return null;
        }

        $port = $parts['port'] ?? 443;

        return 'https://'.strtolower($parts['host']).($port === 443 ? '' : ':'.$port);
    }
}
