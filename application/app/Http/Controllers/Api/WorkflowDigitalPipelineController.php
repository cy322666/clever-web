<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Workflows\Workflow;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Workflows\WorkflowConnectionAccess;
use App\Services\Workflows\WorkflowDigitalPipelineToken;
use App\Services\Workflows\WorkflowManualAmoCrmRunService;
use App\Services\Workflows\WorkflowStartNodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class WorkflowDigitalPipelineController extends Controller
{
    public function __invoke(
        Request $request,
        WorkflowDigitalPipelineToken $tokens,
        WidgetSubscriptionAccessService $access,
        WorkflowManualAmoCrmRunService $runs,
    ): JsonResponse {
        $payload = $request->isJson() ? $request->json()->all() : $request->request->all();
        $scope = Validator::make($payload, [
            'account_id' => ['required', 'integer', 'min:1'],
            'subdomain' => ['required', 'string', 'regex:/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i'],
            'action.settings.widget.settings.workflow_id' => ['required', 'integer', 'min:1'],
            'action.settings.widget.settings.dp_token' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
        ]);
        if ($scope->fails()) {
            return $this->forbidden();
        }

        $scope = $scope->validated();
        $settings = $scope['action']['settings']['widget']['settings'];
        $workflowId = (int) $settings['workflow_id'];
        $accounts = WorkflowConnectionAccess::accounts()
            ->where('amo_account_id', (int) $scope['account_id'])
            ->whereRaw('LOWER(subdomain) = ?', [strtolower($scope['subdomain'])])
            ->where('active', true)
            ->whereNotNull('refresh_token')->where('refresh_token', '<>', '')
            ->whereHas('user', fn ($query) => $query->where('active', true))
            ->limit(2)->get();
        $account = $accounts->first();
        if ($accounts->count() !== 1) {
            return $this->forbidden();
        }

        $event = Validator::make($payload, [
            'event.data.id' => ['required', 'integer', 'min:1'],
            'event.data.element_type' => ['required', 'integer', 'in:2,12'],
            'event.data.name' => ['nullable', 'string', 'max:255'],
            'event.data.pipeline_id' => ['nullable', 'integer', 'min:1'],
            'event.data.status_id' => ['nullable', 'integer', 'min:1'],
        ]);
        if ($event->fails()) {
            return response()->json(['ok' => false, 'message' => 'Некорректное событие Digital Pipeline.'], 422);
        }

        $data = $event->validated()['event']['data'];
        $customer = (int) $data['element_type'] === 12;
        $entity = $customer ? 'customer' : 'lead';
        $startType = $customer ? 'digital-pipeline-customer' : 'digital-pipeline';
        $token = $settings['dp_token'];
        if ((!$tokens->matches($account, $workflowId, $token, $entity)
                && !$tokens->matches($account, $workflowId, $token, 'both'))
            || !$access->canUse((int) $account->user_id, 'workflows')) {
            return $this->forbidden();
        }

        $workflow = Workflow::query()->whereKey($workflowId)
            ->where(config('filament-workflows.tenancy.column', 'user_id'), $account->user_id)
            ->where('is_active', true)
            ->first();
        if (!$workflow || WorkflowStartNodes::ofType($workflow->definition ?? [], $startType) === []) {
            return response()->json(['ok' => false, 'message' => 'Запуск Digital Pipeline недоступен.'], 404);
        }

        $id = (int) $data['id'];
        $input = [
            $entity.'_name' => $data['name'] ?? '',
            'status_id' => isset($data['status_id']) ? (int) $data['status_id'] : null,
        ];
        if (!$customer) {
            $input['pipeline_id'] = isset($data['pipeline_id']) ? (int) $data['pipeline_id'] : null;
        }
        $run = DB::transaction(fn () => $customer
            ? $runs->startDigitalPipelineForCustomer($workflow, $account, $id, $input)
            : $runs->startDigitalPipelineForLead($workflow, $account, $id, $input));

        return response()->json(['ok' => true, 'queued' => true, 'run_id' => $run['run_id'], 'run_ulid' => $run['run_ulid']], 202);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['ok' => false, 'message' => 'Доступ к запуску Digital Pipeline запрещён.'], 403);
    }
}
