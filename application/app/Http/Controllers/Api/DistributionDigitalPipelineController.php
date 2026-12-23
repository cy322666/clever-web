<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\Distribution\ResponsibleSend;
use App\Models\Integrations\Distribution\DistributionOutcome;
use App\Models\Integrations\Distribution\Transaction;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Distribution\WidgetConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class DistributionDigitalPipelineController extends Controller
{
    public function __invoke(Request $request, WidgetSubscriptionAccessService $subscriptions): JsonResponse
    {
        $payload = $request->isJson() ? $request->json()->all() : $request->request->all();
        $scope = Validator::make($payload, [
            'account_id' => ['required', 'integer', 'min:1'],
            'subdomain' => ['required', 'string', 'max:63'],
            'action.settings.widget.settings.queue_uuid' => ['required', 'string', 'max:36'],
            'action.settings.widget.settings.queue_token' => ['required', 'string', 'size:64'],
        ]);
        $denied = 'Сохраните очередь в настройках действия amoCRM.';
        abort_if($scope->fails(), 403, $denied);
        $scope = $scope->validated();
        $choice = $scope['action']['settings']['widget']['settings'];
        $key = $choice['queue_uuid'];
        $account = WidgetConnection::forAmoAccount((int) $scope['account_id']);
        abort_unless($account && strtolower($account->subdomain) === strtolower($scope['subdomain']), 403, $denied);
        $setting = $account->user->distribution_settings;
        abort_unless($setting && hash_equals($setting->pipelineToken($account, $key), $choice['queue_token'])
            && $subscriptions->canUse((int) $account->user_id, 'distribution'), 403, $denied);
        $queue = $setting->pipelineQueues()[$key] ?? null;
        abort_unless($setting->active && $queue, 422, 'Очередь распределения отключена или удалена.');

        $event = Validator::make($payload, [
            'event.type' => ['required', 'integer', 'min:1'],
            'event.time' => ['required', 'integer', 'min:1'],
            'event.data.id' => ['required', 'integer', 'min:1'],
            'event.data.element_type' => ['required', 'integer', 'in:2'],
            'event.data.pipeline_id' => ['nullable', 'integer', 'min:1'],
            'event.data.status_id' => ['nullable', 'integer', 'min:1'],
            'event.data.direction_of_movement' => ['nullable', 'string', 'max:32'],
            'action.id' => ['nullable', 'integer', 'min:1'],
        ]);
        abort_if($event->fails(), 422, 'Некорректное событие сделки из воронки amoCRM.');
        $data = $event->validated();
        $lead = $data['event']['data'];
        // Canonical values let JSON and form-encoded deliveries identify the same event.
        $receipt = [
            'source' => 'amo-digital-pipeline', 'account' => (int) $account->id, 'queue' => $key,
            'lead' => (int) $lead['id'], 'event_type' => (int) $data['event']['type'],
            'event_time' => (int) $data['event']['time'], 'action_id' => (int) ($data['action']['id'] ?? 0),
            'pipeline' => (int) ($lead['pipeline_id'] ?? 0), 'stage' => (int) ($lead['status_id'] ?? 0),
            'direction' => $lead['direction_of_movement'] ?? '',
        ];
        $body = json_encode($receipt, JSON_THROW_ON_ERROR);
        $transaction = Transaction::firstOrCreate([
            'user_id' => $account->user_id, 'event_key' => hash('sha256', $setting->id.'|'.$body),
        ], [
            'lead_id' => $receipt['lead'], 'body' => $body, 'type' => $queue['template']['strategy'],
            'template' => $queue['index'], 'queue_uuid' => $key, 'distribution_setting_id' => $setting->id,
            'schedule' => ($queue['template']['schedule'] ?? null) === 'schedule_yes', 'status' => false,
        ]);
        // The receipt already exists when the worker starts. A failed queue publication is retryable.
        try {
            $queued = DB::transaction(function () use ($transaction, $account, $setting): bool {
                $row = Transaction::lockForUpdate()->findOrFail($transaction->id);
                if ($row->pipeline_queued_at || $row->status) {
                    return false;
                }
                if ($row->outcome !== DistributionOutcome::Pending->value) {
                    $row->update(['outcome' => DistributionOutcome::Pending->value]);
                }
                Bus::dispatch((new ResponsibleSend($row->id, $setting->id, $account->user_id, $account))->beforeCommit());
                $row->pipeline_queued_at = now();
                $row->save();

                return true;
            });
        } catch (\Throwable $exception) {
            // A concurrent redelivery may already have queued the receipt after rollback.
            Transaction::whereKey($transaction->id)->whereNull('pipeline_queued_at')->where('status', false)
                ->update(['outcome' => DistributionOutcome::DispatchFailed->value]);
            throw $exception;
        }

        return response()->json(['ok' => true, 'queued' => $queued, 'duplicate' => !$queued, 'transaction_id' => $transaction->id], $queued ? 202 : 200);
    }
}
