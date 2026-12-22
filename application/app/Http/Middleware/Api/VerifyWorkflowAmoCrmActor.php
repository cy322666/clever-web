<?php

namespace App\Http\Middleware\Api;

use App\Services\Integrations\AmoCrmWidgetActorToken;
use App\Services\Workflows\WorkflowConnectionAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyWorkflowAmoCrmActor
{
    public const ACCOUNT = 'workflow_amo_account';
    public const USER_ID = 'workflow_amo_user_id';

    public function __construct(private readonly AmoCrmWidgetActorToken $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $claim = $this->tokens->claims($request, 'workflows');
        abort_unless($claim, 403, 'Не удалось подтвердить авторизацию amoCRM.');

        $accounts = WorkflowConnectionAccess::accounts()
            ->where('amo_account_id', $claim['account_id'])
            ->where('active', true)
            ->whereNotNull('refresh_token')->where('refresh_token', '<>', '')
            ->whereHas('user', fn ($query) => $query->where('active', true))
            ->limit(2)->get();

        abort_unless($accounts->count() === 1, 403, 'Подключите amoCRM к «Потокам».');
        $account = $accounts->first();
        abort_unless($this->tokens->issuedForAccount($claim, $account), 403,
            'Подключение «Потоков» принадлежит другому аккаунту amoCRM.');

        // The SDK reuses this signed actor token until expiry. Its jti identifies
        // the token, not a single HTTP request; validate scope and lifetime on every use.

        $request->attributes->set(self::ACCOUNT, $account);
        $request->attributes->set(self::USER_ID, $claim['user_id']);

        return $next($request);
    }
}
