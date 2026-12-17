<?php

namespace App\Filament\Resources\Integrations\ContactMerge\Pages;

use App\Filament\Resources\Integrations\ContactMergeResource;
use App\Models\Billing\SubscriptionPlan;
use App\Models\Core\Account;
use App\Services\Billing\WidgetSubscriptionAccessService;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Colors\Color;
use Illuminate\Support\Facades\Schema;

final class ManageContactMerge extends ViewRecord
{
    protected static string $resource = ContactMergeResource::class;
    protected static ?string $title = 'Автосклейка дублей контактов';
    protected string $view = 'filament.contact-merge.settings';

    protected function getHeaderActions(): array
    {
        $setting = $this->getRecord();

        return [
            Action::make('enable')->label('Включить')->color(Color::Green)
                ->livewireClickHandlerEnabled(false)
                ->extraAttributes(['data-cm-toggle' => 'on', 'hidden' => (bool) $setting->enabled]),
            Action::make('disable')->label('Выключить')->color(Color::Red)
                ->livewireClickHandlerEnabled(false)
                ->extraAttributes(['data-cm-toggle' => 'off', 'hidden' => ! $setting->enabled]),
            Action::make('connect')->label('Подключить amoCRM')->icon('heroicon-o-key')->color('gray')
                ->visible(fn (): bool => $this->canConnectShared())
                ->livewireClickHandlerEnabled(false)
                ->extraAttributes(['data-cm-connect' => true]),
            Action::make('account')->label('amoCRM')->icon('heroicon-o-link')->color(Color::Slate)
                ->tooltip('Состояние подключения amoCRM')
                ->alpineClickHandler(<<<'JS'
                    $dispatch('open-modal', {id: 'contact-merge-account'})
                    JS)
                ->extraAttributes(['data-cm-account-action' => true, 'hidden' => $this->canConnectShared() || ! $setting->account]),
            Action::make('history')->label('История')->icon('heroicon-o-list-bullet')
                ->alpineClickHandler(<<<'JS'
                    $el.closest('.fi-page').querySelector('[data-tab=history]').click()
                    JS),
        ];
    }

    protected function getViewData(): array
    {
        $setting = $this->getRecord();
        $account = $setting->account;
        $subscription = app(WidgetSubscriptionAccessService::class)->statusFor($setting->user_id, 'contact-merge');

        return [
            'canConnectShared' => $this->canConnectShared(),
            'canConfigure' => $setting->active && $subscription['active'],
            'account' => $account && (int) $account->user_id === (int) $setting->user_id ? $account : null,
            'subscription' => $subscription,
            'plans' => Schema::hasTable('subscription_plans')
                ? SubscriptionPlan::query()->active()->where('widget', 'contact-merge')->orderBy('sort_order')->orderBy('id')
                    ->get(['name', 'price_label', 'price_rub'])
                : collect(),
        ];
    }

    private function canConnectShared(): bool
    {
        $setting = $this->getRecord();
        $account = $setting->account;

        return ! $setting->account_id || ($account && (int) $account->user_id === (int) $setting->user_id
            && in_array($account->widget, [null, Account::DEFAULT_WIDGET], true)
            && (! $account->active || ! $account->amo_account_id || blank($account->refresh_token)));
    }
}
