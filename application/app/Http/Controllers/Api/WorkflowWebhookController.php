<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Core\Account;
use App\Models\Workflows\Workflow;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Workflows\WorkflowAmoCrmWebhookService;
use App\Services\Workflows\WorkflowGenericWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkflowWebhookController extends Controller
{
    public function amoCrm(
        Request $request,
        Account $account,
        string $signature,
        WorkflowAmoCrmWebhookService $webhooks,
    ): JsonResponse {
        if (!$webhooks->signatureIsValid($account, $signature)) {
            return response()->json([
                'ok' => false,
                'message' => 'Неверная подпись вебхука.',
            ], 403);
        }

        if (!\App\Services\Workflows\WorkflowConnectionAccess::isWidgetAccount($account)
            || !$account->active || !filled($account->refresh_token)) {
            return response()->json(['ok' => false, 'message' => 'Подключите виджет «Потоки» к amoCRM.'], 403);
        }

        if (!app(WidgetSubscriptionAccessService::class)->canUse((int)$account->user_id, 'workflows')) {
            return response()->json([
                'ok' => false,
                'message' => 'Доступ к виджету «Сценарии» не активирован.',
            ], 403);
        }

        $result = $webhooks->handleIncomingWebhook($account, $request->all(), $request->headers->all());

        return response()->json([
            'ok' => true,
            'events' => $result['events'],
            'started' => $result['started'],
            'queued' => $result['started'],
        ], 202);
    }

    public function generic(
        Request $request,
        Workflow $workflow,
        string $signature,
        WorkflowGenericWebhookService $webhooks,
    ): JsonResponse {
        if (!$webhooks->signatureIsValid($workflow, $signature)) {
            return response()->json([
                'ok' => false,
                'message' => 'Неверная подпись вебхука.',
            ], 403);
        }

        if (!$webhooks->canCapture($workflow)) {
            return response()->json([
                'ok' => false,
                'message' => 'Запуск сценария по вебхуку выключен.',
            ], 404);
        }

        // The signed test URL only captures input, even while the workflow is active.
        if ($request->query('_workflow_test') === '1') {
            $preview = $webhooks->captureIncomingWebhook($workflow, $request);
            return response()->json(['ok' => true, 'started' => false, 'queued' => false, 'preview_id' => $preview['id']], 202);
        }

        if (!app(WidgetSubscriptionAccessService::class)->canUse((int)$workflow->user_id, 'workflows')) {
            $preview = $webhooks->captureIncomingWebhook($workflow, $request);

            return response()->json([
                'ok' => true,
                'started' => false,
                'queued' => false,
                'preview_id' => $preview['id'],
                'message' => 'Вебхук получен. Для запуска сценария нужен активный доступ к виджету.',
            ], 202);
        }

        if (!$webhooks->canReceive($workflow)) {
            $preview = $webhooks->captureIncomingWebhook($workflow, $request);

            return response()->json([
                'ok' => true,
                'started' => false,
                'queued' => false,
                'preview_id' => $preview['id'],
                'message' => 'Вебхук получен. Запуск пропущен, поскольку сценарий выключен.',
            ], 202);
        }

        $result = $webhooks->handleIncomingWebhook($workflow, $request);

        return response()->json([
            'ok' => true,
            'started' => true,
            'queued' => true,
            'run_id' => $result['run_id'],
            'run_ulid' => $result['run_ulid'],
            'preview_id' => $result['preview_id'],
        ], 202);
    }
}
