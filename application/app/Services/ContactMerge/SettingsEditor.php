<?php

namespace App\Services\ContactMerge;

use App\Jobs\ContactMerge\ConnectWebhooks;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\Rules\ContactMergeRules;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

final class SettingsEditor
{
    public function __construct(private Access $access, private Discovery $discovery) {}

    public function settings(Setting $setting): array
    {
        $this->authorizeOwner($setting);
        $allowed = $this->access->subscribed($setting);
        $account = $setting->account;

        return [
            'settings' => $setting->options(),
            'active' => $setting->enabled,
            'can_edit' => $allowed,
            'write_enabled' => $allowed && $setting->enabled,
            'account' => $account && (int) $account->user_id === (int) $setting->user_id ? $account->subdomain : null,
            'connected_at' => $setting->connected_at,
            'webhook_notice' => $allowed ? ChangePolling::notice($setting) : null,
        ] + $this->loadCatalogs($setting, $allowed);
    }

    public function catalogs(Setting $setting): array
    {
        $this->authorizeOwner($setting);

        return $this->loadCatalogs($setting, $this->access->subscribed($setting));
    }

    public function save(Setting $setting, array $input): array
    {
        $this->authorizeOwner($setting);

        return DB::transaction(function () use ($setting, $input): array {
            $locked = Setting::whereKey($setting->id)->where('user_id', $setting->user_id)
                ->where('account_id', $setting->account_id)->lockForUpdate()->firstOrFail();
            abort_unless($this->access->subscribed($locked), 403);

            $old = $locked->options();
            $input = Validator::make($input, [
                'active' => 'required_without:settings|boolean',
                'settings' => ['required_without:active', 'array:'.implode(',', array_keys($old)), 'min:1'],
                'settings.groups' => 'required_with:settings|array|max:50',
                'settings.groups.*' => 'array|max:50',
                'settings.delay_seconds' => 'required_with:settings|integer|min:0|max:2592000',
                'settings.auto_enabled' => 'required_with:settings|boolean',
            ])->validate();
            $options = $old;
            if (array_key_exists('settings', $input)) {
                $options = array_replace(ContactMergeRules::defaults(), $input['settings']);
                $options['auto_enabled'] = (bool) $options['auto_enabled'];
                $options['delay_seconds'] = (int) $options['delay_seconds'];
                try {
                    new ContactMergeRules($options);
                } catch (InvalidArgumentException $error) {
                    throw ValidationException::withMessages(['settings' => $error->getMessage()]);
                }
            }

            $wasEnabled = $locked->enabled;
            $locked->fill(['enabled' => $input['active'] ?? $wasEnabled, 'settings' => $options]);
            if (! $locked->enabled || ! $options['auto_enabled']) {
                $locked->connected_at = null;
                DB::afterCommit(fn () => ChangePolling::stop($locked));
            }
            $locked->save();
            if ($locked->enabled && $options['auto_enabled']) {
                if (! $old['auto_enabled'] || ! $wasEnabled || ! $locked->connected_at) {
                    ConnectWebhooks::dispatchAfterCommit($locked->id, $locked->account_id);
                }
                if (! $old['auto_enabled'] || ! $wasEnabled || Arr::except($old, ['delay_seconds']) !== Arr::except($options, ['delay_seconds'])) {
                    $this->discovery->reindex($locked);
                }
            }

            return ['settings' => $options, 'active' => $locked->enabled, 'connected_at' => $locked->connected_at,
                'webhook_notice' => ChangePolling::notice($locked)];
        });
    }

    private function authorizeOwner(Setting $setting): void
    {
        $user = auth()->user();
        abort_unless($user?->active && (int) $user->getKey() === (int) $setting->user_id, 403);
    }

    private function loadCatalogs(Setting $setting, bool $allowed): array
    {
        $catalogs = ['fields' => [], 'tags' => []];
        if (! $allowed) {
            return $catalogs;
        }

        foreach (array_keys($catalogs) as $catalog) {
            try {
                $key = implode('.', ['cm.editor', $setting->account_id, $setting->account->amo_account_id, $catalog]);
                $catalogs[$catalog] = Cache::remember($key, 600, fn () => app()->makeWith(AmoContactMergeService::class, ['account' => $setting->account])->{$catalog}());
            } catch (Throwable) {
                // The other catalog and the saved rules remain available during an amoCRM outage.
            }
        }

        return $catalogs;
    }
}
