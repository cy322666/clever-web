<?php

namespace App\Services\Sqns;

use App\Models\App;
use App\Models\Integrations\Sqns\Setting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class BranchBilling
{
    public const MAX_BRANCHES = 32767;

    public const SUPPORT_CHAT_URL = 'https://t.me/cleverplatform_support_bot';

    public const PERIODS = [
        3 => '3 месяца',
        6 => '6 месяцев',
        12 => '12 месяцев',
        24 => '24 месяца',
    ];

    public function appFor(Setting $setting, bool $lock = false): ?App
    {
        if (! $setting->exists || ! $setting->user_id) {
            return null;
        }

        return App::query()
            ->where('user_id', $setting->user_id)
            ->where('name', 'sqns')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->latest('id')
            ->first();
    }

    public function allowsVisit(Setting $setting, int $organizationId): bool
    {
        $paidBranches = $this->appFor($setting)?->sqnsPaidBranches() ?? 1;
        $licensed = array_slice($setting->branchOrganizationIds(), 0, $paidBranches);

        // Visits saved before SQNS supplied an organization belong to the primary branch.
        $organizationId = $organizationId ?: (int) $setting->organization_id;

        return in_array($organizationId, $licensed, true);
    }

    public function validateSettings(Setting $setting, array $branches, int $paidBranches): void
    {
        $organizations = $setting->branchOrganizationIds($branches);
        if (count($organizations) <= $paidBranches || array_diff($organizations, $setting->branchOrganizationIds()) === []) {
            return;
        }

        throw ValidationException::withMessages([
            'data.branch_settings' => "Оплачено филиалов: {$paidBranches}. Чтобы добавить филиал, напишите в поддержку.",
        ]);
    }
}
