<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Integrations\Adesk\Setting;
use App\Models\Payments\Sync;
use App\Services\Payments\Adesk\AdeskException;
use App\Services\Payments\Adesk\Card;
use App\Services\Payments\Adesk\WidgetAuth;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdeskController extends Controller
{
    public function card(Request $request, WidgetAuth $auth, Card $card): JsonResponse
    {
        $setting = $auth->authenticate((string) $request->header('X-Auth-Token'));
        $input = $request->validate([
            'action' => 'required|in:show,options,create,edit,cancel,match,refresh,retry',
            'lead_id' => 'required|integer|min:1',
            'revision' => 'required_if:action,create,edit,cancel,match,retry|integer|min:0',
            'uuid' => 'required_if:action,edit,cancel,match|uuid',
            'operation_id' => 'required_if:action,match|integer|min:1',
            'adjust_plan' => 'boolean',
            'sync_id' => 'required_if:action,retry|integer|min:1',
            'amount' => 'required_if:action,edit|integer|between:1,99999999999999',
            'date' => 'required_if:action,edit|date_format:Y-m-d',
            'contractor_id' => 'nullable|integer|min:1', 'contractor_name' => 'nullable|string|max:255',
            'create_contractor' => 'boolean', 'project_id' => 'nullable|integer|min:1',
            'plans' => 'required_if:action,create|array|list|min:1',
            'plans.*' => 'array:date,amount',
            'plans.*.date' => 'required|date_format:Y-m-d|after:today',
            'plans.*.amount' => 'required|integer|between:1,99999999999999',
        ]);

        try {
            $result = Cache::lock("payments:{$setting->id}", 150)->block(3, fn () => $card->run($setting->refresh(), $input));

            return response()->json($result)->header('Cache-Control', 'no-store');
        } catch (AdeskException $e) {
            return response()->json(['message' => $e->getMessage()], in_array($e->getCode(), [403, 409], true) ? $e->getCode() : 422);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Идёт синхронизация. Обновите карточку через несколько секунд.'], 409);
        } catch (Throwable $e) {
            Log::warning('adesk.card', ['connection' => $setting->id, 'exception' => $e::class, 'code' => $e->getCode()]);

            return response()->json(['message' => 'Не удалось получить данные. Проверьте подключение amoCRM и Adesk.'], 502);
        }
    }

    public function hook(Request $request, Setting $setting, string $signature): JsonResponse
    {
        abort_unless(hash_equals($setting->signature(), $signature)
            && \App\Models\App::allowsWidget('adesk', (int) $setting->user_id), 403);
        $event = $request->validate([
            'eventId' => 'required|uuid', 'eventType' => 'required|in:transaction.created,transaction.updated,transaction.deleted,transaction.confirmed',
            'data' => 'required|array|min:1', 'data.*.id' => 'required|integer|min:1',
        ]);
        if ($setting->enabled) {
            DB::transaction(function () use ($setting, $event) {
                foreach ($event['data'] as $row) {
                    Sync::enqueue($setting->id, 'webhook', ['type' => $event['eventType'], 'id' => (int) $row['id']],
                        key: 'hook:'.$event['eventId'].':'.$row['id']);
                }
            });
        }

        return response()->json(['ok' => true]);
    }
}
