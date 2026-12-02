<?php

namespace App\Http\Middleware\Api;

use Closure;
use Illuminate\Http\Request;

final class BlockLegacyAmoCrmRequests
{
    public function handle(Request $request, Closure $next): never
    {
        abort(403, 'Этот устаревший вызов amoCRM отключён. Обновите подключение виджета.');
    }
}
