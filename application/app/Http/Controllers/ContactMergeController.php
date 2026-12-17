<?php

namespace App\Http\Controllers;

use App\Jobs\ContactMerge\ConnectWebhooks;
use App\Models\Core\Account;
use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\amoCRM\Client;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\ContactMerge\Access;
use App\Services\ContactMerge\SharedAuthorization;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\Discovery;
use App\Services\ContactMerge\Operations;
use App\Services\ContactMerge\Rules\ContactMergeRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ContactMergeController extends Controller
{
    public function __construct(private Access $access, private Discovery $discovery) {}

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

        return $this->settings($request);
    }

    public function settings(Request $request): JsonResponse
    {
        $setting = $this->setting($request);
        $allowed = $this->access->subscribed($setting);
        $fields = [];
        if ($allowed) {
            try {
                $fields = Cache::remember('cm.fields.'.$setting->account_id.'.'.$setting->account->amo_account_id, 600,
                    fn () => app()->makeWith(AmoContactMergeService::class, ['account' => $setting->account])->fields());
            } catch (\Throwable) {
                // The rule editor can also use a known field ID when the catalog is unavailable.
            }
        }

        return response()->json(['settings' => $setting->options(), 'active' => $setting->enabled,
            'write_enabled' => $allowed && $setting->enabled, 'fields' => $fields,
            'account' => $setting->account?->subdomain, 'connected_at' => $setting->connected_at]);
    }

    public function update(Request $request): JsonResponse
    {
        $setting = $this->setting($request);
        abort_unless($this->access->subscribed($setting), 403);
        $keys = array_keys($setting->options());
        $input = $request->validate([
            'active' => 'required|boolean', 'settings' => ['required', 'array:'.implode(',', $keys)],
            'settings.groups' => 'required|array|max:50', 'settings.groups.*' => 'array|max:50',
            'settings.delay_seconds' => 'required|integer|min:0|max:2592000',
            'settings.auto_enabled' => 'required|boolean',
        ]);
        $options = array_replace(ContactMergeRules::defaults(), $input['settings']);
        $options['auto_enabled'] = (bool) $options['auto_enabled'];
        $options['delay_seconds'] = (int) $options['delay_seconds'];
        try {
            new ContactMergeRules($options);
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['settings' => $error->getMessage()]);
        }
        DB::transaction(function () use ($setting, $input, $options) {
            $locked = Setting::where('account_id', $setting->account_id)->whereKey($setting->id)->lockForUpdate()->firstOrFail();
            $old = $locked->options();
            $wasEnabled = $locked->enabled;
            $locked->update(['enabled' => $input['active'], 'settings' => $options]);
            if ($locked->enabled && $options['auto_enabled']) {
                if (! $old['auto_enabled'] || ! $wasEnabled || ! $locked->connected_at) {
                    ConnectWebhooks::dispatch($locked->id, $locked->account_id)->afterCommit();
                }
                if (! $old['auto_enabled'] || ! $wasEnabled || Arr::except($old, ['delay_seconds']) !== Arr::except($options, ['delay_seconds'])) {
                    $this->discovery->reindex($locked);
                }
            }
        });

        return response()->json(['settings' => $options, 'active' => (bool) $input['active']]);
    }

    public function scans(Request $request): JsonResponse
    {
        $mode = $request->validate(['mode' => 'required|in:analyze,merge'])['mode'];

        return response()->json(['id' => $this->discovery->start($this->setting($request), $mode)], 202);
    }

    public function history(Request $request): JsonResponse
    {
        $input = $request->validate(['contact_id' => 'nullable|integer|min:1', 'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d', 'page' => 'sometimes|integer|min:1']);
        $query = Operation::forSetting($this->setting($request));
        if ($id = $input['contact_id'] ?? null) {
            $query->where(fn ($q) => $q->where('primary_id', $id)->orWhere('secondary_id', $id));
        }
        if ($from = $input['from'] ?? null) {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to = $input['to'] ?? null) {
            $query->whereDate('created_at', '<=', $to);
        }
        $columns = ['id', 'primary_id', 'secondary_id', 'status', 'source', 'reasons', 'detail', 'created_at', 'run_id'];
        $query->select($columns)->selectRaw("case when status in ('merged', 'review') and unmerge_hash is not null and undo_submitted_at is null then 1 else 0 end as undo_available");
        $rows = $query->latest('id')->paginate(40)->through(fn (Operation $op) => $op->only($columns) + ['can_undo' => (bool) $op->undo_available]);

        return response()->json($rows);
    }

    public function statistics(Request $request): JsonResponse
    {
        $setting = $this->setting($request);
        $counts = Operation::forSetting($setting)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $stats = $this->discovery->stats($setting);

        return response()->json(['counts' => $counts, 'scan' => $stats['last_run'], 'indexed_contacts' => $stats['indexed_contacts']]);
    }

    public function undo(Request $request, Operations $operations): JsonResponse
    {
        $ids = $request->validate(['ids' => 'required|array|min:1|max:250', 'ids.*' => 'required|integer|min:1|distinct'])['ids'];
        $setting = $this->setting($request);
        abort_unless($this->access->canRun($setting), 403);

        return response()->json(['queued' => $operations->queueUndo($setting, $ids)], 202);
    }
}
