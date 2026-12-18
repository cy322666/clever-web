<?php

namespace App\Services\ContactMerge;

use App\Models\Billing\WidgetSubscription;
use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use Illuminate\Support\Facades\Schema;

final class TrialLimit
{
    public const LIMIT = 100;

    public const EXHAUSTED = 'Лимит тестового периода исчерпан. На платном тарифе количество склеек не ограничено.';

    /** Null means the active subscription has no trial limit. Access is checked separately. */
    public static function remaining(Setting $setting): ?int
    {
        if (! Schema::hasTable('widget_subscriptions')) {
            return null;
        }

        $subscription = WidgetSubscription::query()->where('user_id', $setting->user_id)
            ->forWidget('contact-merge')->latest('id')->first(['status', 'starts_at']);
        if ($subscription?->status !== WidgetSubscription::STATUS_TRIAL) {
            return null;
        }

        // Include archived and reversed merges. An unresolved POST retains its slot
        // even after a timeout because amoCRM may still complete it asynchronously.
        $operations = Operation::forSetting($setting)->where(function ($query) {
            $query->whereIn('status', ['merged', 'undo_queued', 'undo_verifying', 'undone'])
                ->orWhere(fn ($q) => $q->whereIn('status', ['verifying', 'review'])->whereNotNull('submitted_at'));
        });
        if ($subscription->starts_at) {
            $operations->whereRaw('coalesce(submitted_at, created_at) >= ?', [$subscription->starts_at]);
        }

        return max(0, self::LIMIT - $operations->count());
    }
}
