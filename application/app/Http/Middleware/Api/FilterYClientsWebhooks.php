<?php

namespace App\Http\Middleware\Api;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FilterYClientsWebhooks
{
    public function handle(Request $request, Closure $next): Response
    {
        // Run before StoreApiRequest and route model binding, even for a busy branch.
        if ($request->routeIs('yclients.hook') && ! $this->isRecord($request)) {
            return response()->json(['ok' => true]);
        }

        return $next($request);
    }

    private function isRecord(Request $request): bool
    {
        $resource = $request->input('resource');
        if ($resource !== null && $resource !== '') {
            return is_string($resource) && strtolower(trim($resource)) === 'record';
        }

        // Older record deliveries omit resource. Generic IDs alone also occur on stock events.
        return $request->filled(['resource_id', 'company_id'])
            && $request->hasAny(['data.attendance', 'data.visit_id', 'data.datetime']);
    }
}
