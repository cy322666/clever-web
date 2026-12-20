<?php

namespace App\Filament\App\Auth;

use App\Filament\App\Pages\Onboarding;
use App\Services\Integrations\AmoCrmWidgetEntry;
use App\Services\Integrations\IntegrationReturnTarget;
use Filament\Actions\Action;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;

class WidgetFirstAccess extends RequestPasswordReset
{
    #[Locked]
    public string $widget;

    public function mount(?string $widget = null): void
    {
        abort_unless(AmoCrmWidgetEntry::configured($widget), 404);
        $this->widget = $widget;
        $user = Filament::auth()->user();

        if (! $user) {
            if (! AmoCrmWidgetEntry::createsAccountOnInstall($widget)) {
                $this->redirect(AmoCrmWidgetEntry::loginUrl($widget));

                return;
            }
            parent::mount();

            return;
        }

        $userId = (int) $user->getAuthIdentifier();
        $ownerId = AmoCrmWidgetEntry::expectedOwner($widget);
        abort_if($ownerId !== null && $ownerId !== $userId, 403, 'Войдите в кабинет Clever, к которому подключён этот виджет.');
        $target = app(IntegrationReturnTarget::class)->forUser($userId, $widget);
        session()->forget("amo_widget_owners.{$widget}");
        if ($target && $user->needsOnboarding()) {
            session()->put('amo_widget_onboarding', ['owner' => $userId, 'widget' => $widget]);
            $this->redirect(Onboarding::getUrl());

            return;
        }

        $this->redirect($target ?? route('filament.app.pages.dashboard'));
    }

    public function request(): void
    {
        AmoCrmWidgetEntry::withPasswordLink($this->widget, fn () => parent::request());
    }

    public function getHeading(): string
    {
        return 'Первый вход в Clever';
    }

    public function getTitle(): string
    {
        return $this->getHeading();
    }

    public function getSubheading(): Htmlable
    {
        return view('filament.auth.widget-first-access', [
            'widgetName' => config("widget_lifecycle.labels.{$this->widget}") ?? config("integrations.definitions.{$this->widget}.title", ucfirst($this->widget)),
            'loginUrl' => AmoCrmWidgetEntry::loginUrl($this->widget),
        ]);
    }

    protected function getRequestFormAction(): Action
    {
        return parent::getRequestFormAction()->label('Получить ссылку для пароля');
    }
}
