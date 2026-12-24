<?php

namespace App\Http\Middleware\Api;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Redis\Limiters\DurationLimiter;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;

final class ThrottleYClientsRecords
{
    private const LIMIT = 60;

    public function handle(Request $request, Closure $next): Response
    {
        // Transferred installations can receive webhooks on the previous owner's URL.
        $owner = $request->route('user');
        abort_unless($owner instanceof User, 403);

        $companyId = filter_var($request->input('company_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if (! $companyId) {
            return response()->json(['ok' => false, 'message' => 'Не указан филиал YClients.'], 422);
        }

        $limiter = new DurationLimiter(
            Redis::connection('cache'),
            "yclients:webhook:record:{$owner->getKey()}:{$companyId}",
            self::LIMIT,
            60,
        );

        if (! $limiter->acquire()) {
            $response = response()->json(['ok' => false, 'message' => 'Превышен лимит запросов.'], 429);
            $response->headers->set('Retry-After', (string) max(1, $limiter->decaysAt - time()));
            $response->headers->set('X-RateLimit-Reset', (string) $limiter->decaysAt);
        } else {
            $response = $next($request);
        }

        $response->headers->set('X-RateLimit-Limit', (string) self::LIMIT);
        $response->headers->set('X-RateLimit-Remaining', (string) $limiter->remaining);

        return $response;
    }
}
