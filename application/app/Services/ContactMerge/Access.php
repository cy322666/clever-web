<?php

namespace App\Services\ContactMerge;

use App\Models\App;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\Billing\WidgetSubscriptionAccessService;

class Access
{
    public function subscribed(Setting $setting): bool
    {
        $account = $setting->account;

        return $setting->active && $setting->user?->active && $account?->active && $account->amo_account_id > 0
            && in_array($account->zone ?: 'ru', ['ru', 'amocrm.ru'], true)
            && in_array($account->widget, ['contact-merge', 'default', null], true)
            && (int) $account->user_id === (int) $setting->user_id
            && $setting->app()->where('status', App::STATE_ACTIVE)->exists()
            && app(WidgetSubscriptionAccessService::class)->canUse((int) $setting->user_id, 'contact-merge');
    }

    public function canRun(Setting $setting): bool
    {
        return $setting->enabled && $this->subscribed($setting);
    }
}
