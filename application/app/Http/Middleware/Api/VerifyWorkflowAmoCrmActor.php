<?php

namespace App\Http\Middleware\Api;

use App\Services\Workflows\WorkflowConnectionAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class VerifyWorkflowAmoCrmActor
{
    public const ACCOUNT = 'workflow_amo_account';
    public const USER_ID = 'workflow_amo_user_id';

    private const CLOCK_SKEW = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $tokens = $request->headers->all('x-auth-token');
        $claim = count($tokens) === 1 ? $this->verifiedClaims($tokens[0]) : null;
        abort_unless($claim, 403, 'Не удалось подтвердить авторизацию amoCRM.');

        $accounts = WorkflowConnectionAccess::accounts()
            ->where('amo_account_id', $claim['account_id'])
            ->where('active', true)
            ->whereNotNull('refresh_token')->where('refresh_token', '<>', '')
            ->whereHas('user', fn ($query) => $query->where('active', true))
            ->limit(2)->get();

        abort_unless($accounts->count() === 1, 403, 'Подключите amoCRM к «Потокам».');
        $account = $accounts->first();
        $subdomain = trim((string) $account->subdomain);
        $zone = trim((string) ($account->zone ?: 'ru'));
        $domain = str_contains($zone, '.') ? $zone : 'amocrm.'.$zone;
        $expectedIssuer = 'https://'.$subdomain.'.'.$domain;
        abort_unless($subdomain !== '' && $this->origin($claim['iss']) === strtolower($expectedIssuer), 403,
            'Подключение «Потоков» принадлежит другому аккаунту amoCRM.');

        $cacheKey = 'workflow-amo-widget-jti:'.hash('sha256', $claim['client_uuid'].'|'.$claim['jti']);
        $ttl = max(1, $claim['exp'] + self::CLOCK_SKEW - now()->timestamp);
        abort_unless(Cache::store(config('widget_lifecycle.install_status_store'))->add($cacheKey, true, $ttl),
            403, 'Запрос amoCRM уже использован. Повторите действие.');

        $request->attributes->set(self::ACCOUNT, $account);
        $request->attributes->set(self::USER_ID, $claim['user_id']);

        return $next($request);
    }

    private function verifiedClaims(string $token): ?array
    {
        $oauth = config('services.amocrm.widgets.workflows');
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
