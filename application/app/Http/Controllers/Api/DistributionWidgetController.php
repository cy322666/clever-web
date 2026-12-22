<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\amoCRM\Staff;
use App\Models\Core\Account;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Distribution\WidgetConnection;
use App\Services\Integrations\AmoCrmWidgetActorToken;
use App\Services\Workflows\WorkflowAmoCrmActorAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DistributionWidgetController extends Controller
{
    public function __construct(
        private readonly AmoCrmWidgetActorToken $tokens,
        private readonly WidgetSubscriptionAccessService $subscriptions,
    ) {}

    public function queues(Request $request, WorkflowAmoCrmActorAccess $rights): JsonResponse
    {
        [$account, $actorId] = $this->actor($request);
        $rights->assertCanConfigureDigitalPipeline($account, $actorId);
        $setting = $account->user->distribution_settings;
        $queues = [];
        if ($setting?->active) {
            foreach ($setting->pipelineQueues() as $key => $queue) {
                $queues[] = [
                    'id' => (string) $key,
                    'name' => trim((string) ($queue['template']['name'] ?? '')) ?: 'Очередь #'.($queue['index'] + 1),
                    'queue_token' => $setting->pipelineToken($account, (string) $key),
                ];
            }
        }

        return response()->json(['ok' => true, 'queues' => $queues])->header('Cache-Control', 'no-store');
    }

    public function availability(Request $request): JsonResponse
    {
        [$account, $actorId] = $this->actor($request);
        $staff = Staff::query()->where('user_id', $account->user_id)->where('staff_id', $actorId)->where('active', true);
        if ($request->isMethod('PUT')) {
            $data = $request->validate(['available' => ['required', 'boolean']]);
            $staff->update(['distribution_available' => (bool) $data['available']]);
        }
        $available = $staff->value('distribution_available');
        abort_if($available === null, 404, 'Обновите список сотрудников amoCRM в настройках распределения Clever.');

        return response()->json(['available' => (bool) $available])->header('Cache-Control', 'no-store');
    }

    /** @return array{Account, int} */
    private function actor(Request $request): array
    {
        $claim = $this->tokens->claims($request, 'distribution');
        abort_unless($claim, 403, 'Не удалось подтвердить пользователя amoCRM.');
        $account = WidgetConnection::forAmoAccount($claim['account_id']);
        abort_unless($account && $this->tokens->issuedForAccount($claim, $account), 403, 'Подключите этот аккаунт amoCRM к распределению в Clever.');
        abort_unless($this->subscriptions->canUse((int) $account->user_id, 'distribution'), 403, 'Доступ к распределению не активен.');

        return [$account, $claim['user_id']];
    }
}
