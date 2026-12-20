<?php

namespace App\Filament\App\Auth;

use App\Services\Integrations\AmoCrmWidgetEntry;
use App\Support\Filament\PanelRedirect;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;

class Login extends \Filament\Auth\Pages\Login
{
    #[Locked]
    public ?string $widget = null;

    public function mount(): void
    {
        Log::debug(__METHOD__);

        $widget = request()->query('widget');
        $this->widget = AmoCrmWidgetEntry::configured($widget) ? $widget : null;

        if (Filament::auth()->check()) {
            redirect()->to($this->widget ? AmoCrmWidgetEntry::url($this->widget) : PanelRedirect::intendedOrDashboard(request()));

            return;
        }

        parent::mount();
    }

    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();
        if ($response && $this->widget) {
            session()->put('url.intended', AmoCrmWidgetEntry::url($this->widget));
        }

        return $response;
    }

    public function getHeading(): string|Htmlable|null
    {
        if ($this->widget && blank($this->userUndertakingMultiFactorAuthentication)) {
            return 'Вход в «'.AmoCrmWidgetEntry::label($this->widget).'»';
        }

        return parent::getHeading();
    }

    public function getSubheading(): string|Htmlable|null
    {
        if (! $this->widget || filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getSubheading();
        }

        if (! AmoCrmWidgetEntry::createsAccountOnInstall($this->widget)) {
            return $this->registerAction()->url(route('filament.app.auth.register', ['widget' => $this->widget]));
        }

        return Action::make('firstPassword')->link()->label('Первый вход? Задать пароль')->url(AmoCrmWidgetEntry::url($this->widget));
    }
}
