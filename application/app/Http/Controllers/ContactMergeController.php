<?php

namespace App\Http\Controllers;

use App\Models\Core\Account;
use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\amoCRM\Client;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\ContactMerge\Access;
use App\Services\ContactMerge\Discovery;
use App\Services\ContactMerge\Operations;
use App\Services\ContactMerge\SettingsEditor;
use App\Services\ContactMerge\SharedAuthorization;
use App\Services\ContactMerge\TrialLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContactMergeController extends Controller
{
    public function __construct(private Access $access, private Discovery $discovery, private SettingsEditor $editor) {}

    private function setting(Request $request): Setting
    {
        $user = $request->user();
        abort_unless($user?->active, 403);

        return Setting::where('user_id', $user->getKey())->firstOrFail();
    }

    public function connectShared(Request $request): JsonResponse
    {
        $setting = $this->setting($request);
        $accounts = Account::where('user_id', $setting->user_id)->where('active', true)
            ->where(fn ($q) => $q->where('widget', Account::DEFAULT_WIDGET)->orWhereNull('widget'))
            ->whereNotNull('refresh_token')->where('refresh_token', '<>', '')->limit(2)->get();
        if ($accounts->isEmpty()) {
            return response()->json(['authorization_url' => app(SharedAuthorization::class)->start($setting, $request)]);
        }
        abort_unless($accounts->count() === 1, 422, 'Требуется одно действующее общее подключение amoCRM.');
        $account = $accounts->first();
        abort_if($setting->account_id && $setting->account_id != $account->id, 409, 'Уже привязан другой аккаунт.');
        abort_unless(in_array($account->zone ?: 'ru', ['ru', 'amocrm.ru'], true)
            && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/Di', $account->subdomain ?? ''), 422);
        $remote = app()->makeWith(Client::class, ['account' => $account])->requestV4('GET', '/api/v4/account');
        $remoteId = (int) ($remote['id'] ?? 0);
        abort_unless($remoteId > 0 && strcasecmp((string) ($remote['subdomain'] ?? ''), $account->subdomain) === 0
            && (! $account->amo_account_id || (int) $account->amo_account_id === $remoteId), 409, 'amoCRM не подтвердила аккаунт.');
        DB::transaction(function () use ($setting, $account, $remoteId) {
            $locked = Setting::whereKey($setting->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->account_id && $locked->account_id != $account->id, 409);
            $account = Account::whereKey($account->id)->where('user_id', $locked->user_id)->where('active', true)
                ->where('subdomain', $account->subdomain)->lockForUpdate()->firstOrFail();
            abort_if($account->amo_account_id && (int) $account->amo_account_id !== $remoteId, 409);
            if (! $account->amo_account_id) {
                $account->forceFill(['amo_account_id' => $remoteId])->save();
            }
            $locked->update(['account_id' => $account->id]);
        });
        app(WidgetSubscriptionAccessService::class)->ensureTrialForWidget($setting->user_id, 'contact-merge',
            (int) config('integrations.definitions.contact-merge.trial_days', 7));
        if (! $setting->connected_at) {
            app(\App\Services\ContactMerge\Webhooks::class)->resume($setting->refresh());
        }

        return $this->settings($request);
    }

    public function settings(Request $request): JsonResponse
    {
        return response()->json($this->editor->settings($this->setting($request)));
    }

    public function update(Request $request): JsonResponse
    {
        return response()->json($this->editor->save($this->setting($request), $request->all()));
    }

    public function scans(Request $request): JsonResponse
    {
        $input = $request->validate([
            'mode' => 'required|in:analyze,merge',
            'scope' => 'sometimes|required|in:all,limited|prohibited_unless:mode,merge',
            'limit' => 'bail|required_if:scope,limited|prohibited_if:scope,all|prohibited_unless:mode,merge|integer|min:1',
        ], [
            'limit.required_if' => 'Введите количество склеек.',
            'limit.integer' => 'Введите целое число склеек.',
            'limit.min' => 'Укажите хотя бы одну склейку.',
        ]);
        $limit = isset($input['limit']) ? (int) $input['limit'] : null;

        return response()->json(['id' => $this->discovery->start($this->setting($request), $input['mode'], $limit)], 202);
    }

    public function history(Request $request): JsonResponse
    {
        $input = $request->validate(['contact_id' => 'nullable|integer|min:1', 'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d', 'page' => 'sometimes|integer|min:1']);
        $query = Operation::historyFor($this->setting($request));
        if ($id = $input['contact_id'] ?? null) {
            $query->where(fn ($q) => $q->where('primary_id', $id)->orWhere('secondary_id', $id));
        }
        if ($from = $input['from'] ?? null) {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to = $input['to'] ?? null) {
            $query->whereDate('created_at', '<=', $to);
        }

        return response()->json($query->latest('id')->paginate(40));
    }

    public function statistics(Request $request): JsonResponse
    {
        $setting = $this->setting($request);
        $counts = Operation::historyRows($setting)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $stats = $this->discovery->stats($setting);
        $remaining = TrialLimit::remaining($setting);

        return response()->json([
            'counts' => $counts, 'scan' => $stats['last_run'], 'indexed_contacts' => $stats['indexed_contacts'],
            'trial' => $remaining === null ? null : ['limit' => TrialLimit::LIMIT, 'remaining' => $remaining],
        ]);
    }

    public function undo(Request $request, Operations $operations): JsonResponse
    {
        $ids = $request->validate(['ids' => 'required|array|min:1|max:250', 'ids.*' => 'required|integer|min:1|distinct'])['ids'];
        $setting = $this->setting($request);
        abort_unless($this->access->canRun($setting), 403);

        return response()->json(['queued' => $operations->queueUndo($setting, $ids)], 202);
    }
}
