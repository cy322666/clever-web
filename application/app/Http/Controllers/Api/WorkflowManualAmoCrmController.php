<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Api\VerifyWorkflowAmoCrmActor;
use App\Models\Core\Account;
use App\Models\Workflows\Workflow;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Workflows\WorkflowAmoCrmActorAccess;
use App\Services\Workflows\WorkflowDigitalPipelineToken;
use App\Services\Workflows\WorkflowManualAmoCrmRunService;
use App\Services\Workflows\WorkflowStartNodes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WorkflowManualAmoCrmController extends Controller
{
    public function __construct(
        private readonly WorkflowAmoCrmActorAccess $actors,
        private readonly WorkflowDigitalPipelineToken $pipelineTokens,
    ) {}

    public function index(Request $request, WidgetSubscriptionAccessService $access): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'in:amo-button,amo-bulk,digital-pipeline'],
            'entity' => ['sometimes', 'in:lead,customer'],
        ]);
        $source = $data['source'];
        [$account, $actorId] = $this->actor($request, $access);
        if ($source === 'digital-pipeline') {
            $this->actors->assertCanConfigureDigitalPipeline($account, $actorId);
            $workflows = $this->pipelineWorkflows($account, $data['entity'] ?? null);
        } else {
            $workflows = $this->workflowQuery($account, $source)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Workflow $workflow) => ['id' => (int) $workflow->id, 'name' => (string) $workflow->name]);
        }

        return response()->json(['ok' => true, 'workflows' => $workflows])->header('Cache-Control', 'no-store');
    }

    private function pipelineWorkflows(Account $account, ?string $entity): array
    {
        $query = Workflow::query()
            ->where(config('filament-workflows.tenancy.column', 'user_id'), $account->user_id)
            ->where('is_active', true)
            ->where(function (Builder $starts) use ($entity): void {
                if ($entity !== 'customer') {
                    $starts->withStartType('digital-pipeline');
                }
                if ($entity !== 'lead') {
                    $starts->orWhere(fn (Builder $query) => $query->withStartType('digital-pipeline-customer'));
                }
            });

        $records = [];
        foreach ($query->orderBy('name')->get(['id', 'name', 'definition']) as $workflow) {
            $lead = $entity !== 'customer' && WorkflowStartNodes::ofType($workflow->definition, 'digital-pipeline') !== [];
            $customer = $entity !== 'lead' && WorkflowStartNodes::ofType($workflow->definition, 'digital-pipeline-customer') !== [];
            if (!$lead && !$customer) {
                continue;
            }

            // Earlier widget versions request one list for both pipelines.
            $scope = $lead && $customer ? 'both' : ($customer ? 'customer' : 'lead');
            $suffix = $entity === null && !$lead ? ' (Покупатели)' : '';
            $records[] = [
                'id' => (int) $workflow->id,
                'name' => $workflow->name.$suffix,
                'dp_token' => $this->pipelineTokens->issue($account, (int) $workflow->id, $scope),
            ];
        }

        return $records;
    }

    public function run(
        Request $request,
        WidgetSubscriptionAccessService $access,
        WorkflowManualAmoCrmRunService $manualRuns,
    ): JsonResponse {
        $data = $request->validate([
            'workflow_id' => ['required', 'integer', 'min:1'],
            'lead_id' => ['required', 'integer', 'min:1'],
            'lead_name' => ['nullable', 'string', 'max:255'],
            'source' => ['required', 'in:amo-button'],
        ]);
        [$account, $actorId] = $this->actor($request, $access);
        $workflow = $this->workflowQuery($account, 'amo-button')->findOrFail((int) $data['workflow_id']);
        $leadId = (int) $data['lead_id'];
        $this->actors->assertCanAccessEntities($account, $actorId, [['type' => 'lead', 'id' => $leadId]]);
        $run = DB::transaction(fn () => $manualRuns->startButtonForLead($workflow, $account, $leadId, [
            'lead_name' => $data['lead_name'] ?? '',
        ], $actorId));

        return response()->json([
            'ok' => true,
            'queued' => true,
            'run_id' => $run['run_id'],
            'run_ulid' => $run['run_ulid'],
        ], 202);
    }

    public function bulkRun(
        Request $request,
        WidgetSubscriptionAccessService $access,
        WorkflowManualAmoCrmRunService $manualRuns,
    ): JsonResponse {
        $data = $request->validate([
            'workflow_id' => ['required', 'integer', 'min:1'],
            'entities' => ['required', 'array', 'min:1', 'max:250'],
            'entities.*' => ['required', 'array:type,id'],
            'entities.*.type' => ['required', 'in:lead,contact,company'],
            'entities.*.id' => ['required', 'integer', 'min:1'],
            'source' => ['required', 'in:amo-bulk'],
            'lead_ids' => ['prohibited'],
        ]);
        [$account, $actorId] = $this->actor($request, $access);
        $workflow = $this->workflowQuery($account, 'amo-bulk')->findOrFail((int) $data['workflow_id']);
        $entities = collect($data['entities'])
            ->map(fn (array $entity): array => ['type' => $entity['type'], 'id' => (int) $entity['id']])
            ->unique(fn (array $entity): string => $entity['type'].':'.$entity['id'])->values()->all();
        $this->actors->assertCanAccessEntities($account, $actorId, $entities);

        $runs = DB::transaction(function () use ($manualRuns, $workflow, $account, $entities, $actorId): array {
            $runs = [];
            foreach ($entities as $entity) {
                $run = $manualRuns->startBulkForEntity($workflow, $account, $entity['type'], $entity['id'], $actorId);
                array_push($runs, ...($run['runs'] ?? [$run]));
            }

            return $runs;
        });

        return response()->json([
            'ok' => true,
            'queued' => true,
            'count' => count($runs),
            'entity_count' => count($entities),
            'run_ids' => array_column($runs, 'run_id'),
            'run_ulids' => array_column($runs, 'run_ulid'),
        ], 202);
    }

    /** @return array{Account, int} */
    private function actor(Request $request, WidgetSubscriptionAccessService $access): array
    {
        $account = $request->attributes->get(VerifyWorkflowAmoCrmActor::ACCOUNT);
        $actorId = $request->attributes->get(VerifyWorkflowAmoCrmActor::USER_ID);
        abort_unless($account instanceof Account && is_int($actorId) && $actorId > 0, 403);
        abort_unless($access->canUse((int) $account->user_id, 'workflows'), 403, 'Доступ к «Потокам» не активен.');

        return [$account, $actorId];
    }

    private function workflowQuery(Account $account, string $startType): Builder
    {
        return Workflow::query()
            ->where(config('filament-workflows.tenancy.column', 'user_id'), $account->user_id)
            ->where('is_active', true)
            ->withStartType($startType);
    }
}
