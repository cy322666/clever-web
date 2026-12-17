<?php

namespace App\Services\Sqns;

use App\Models\App;
use App\Models\Billing\SubscriptionInvoiceRequest;
use App\Models\Integrations\Sqns\Setting;
use App\Services\Billing\WidgetSubscriptionAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BranchBilling
{
    public const MAX_BRANCHES = 32767;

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
            'data.branch_settings' => "Оплачено филиалов: {$paidBranches}. Чтобы добавить филиал, запросите счёт.",
        ]);
    }

    public static function amount(int $quantity, int $months): int
    {
        if ($quantity < 1 || $quantity > self::MAX_BRANCHES || ! isset(self::PERIODS[$months])) {
            throw ValidationException::withMessages(['period_months' => 'Выберите срок оплаты и количество филиалов.']);
        }

        return $quantity * (int) preg_replace('/\D/', '', Setting::$cost[$months.'_month']);
    }

    public function requestInvoice(Setting $setting, int $quantity, int $months): void
    {
        $amount = self::amount($quantity, $months);

        DB::transaction(function () use ($setting, $quantity, $months, $amount): void {
            if (! $this->appFor($setting, lock: true)) {
                throw ValidationException::withMessages(['quantity' => 'Сначала установите интеграцию SQNS.']);
            }

            $this->openInvoices((int) $setting->user_id)->firstOrCreate([
                'quantity' => $quantity,
                'period_months' => $months,
                'amount_rub' => $amount,
            ], [
                'status' => SubscriptionInvoiceRequest::STATUS_NEW,
                'contact_email' => $setting->user?->email,
            ]);
        });
    }

    public function confirmInvoice(App $record, int $invoiceId): void
    {
        DB::transaction(function () use ($record, $invoiceId): void {
            $app = App::query()->where('name', 'sqns')->lockForUpdate()->findOrFail($record->id);
            $invoice = $this->openInvoices((int) $app->user_id)->lockForUpdate()->find($invoiceId);

            if (! $invoice) {
                throw ValidationException::withMessages(['invoice_id' => 'Заявка уже обработана или недоступна.']);
            }

            $today = now()->startOfDay();
            $expiresAt = $app->expires_tariff_at ? Carbon::parse($app->expires_tariff_at)->startOfDay() : $today;
            $app->sqns_paid_branches = (int) $invoice->quantity;
            $app->expires_tariff_at = $expiresAt->max($today)->addMonthsNoOverflow((int) $invoice->period_months)->toDateString();
            $app->status = App::STATE_ACTIVE;
            $app->installed_at = $app->installed_at ?: now();
            $app->save();

            Setting::query()->where('user_id', $app->user_id)->firstOrFail()->update(['active' => true]);
            app(WidgetSubscriptionAccessService::class)->syncLegacyAppToManualSubscription($app);

            $invoice->update([
                'status' => SubscriptionInvoiceRequest::STATUS_PAID_MANUAL,
                'resolved_at' => now(),
            ]);
        });
    }

    public function openInvoices(int $userId): Builder
    {
        return SubscriptionInvoiceRequest::query()
            ->withAttributes(['user_id' => $userId, 'widget' => 'sqns'])
            ->whereNotNull('quantity')
            ->whereIn('status', [
                SubscriptionInvoiceRequest::STATUS_NEW,
                SubscriptionInvoiceRequest::STATUS_IN_PROGRESS,
                SubscriptionInvoiceRequest::STATUS_INVOICE_SENT,
            ]);
    }
}
