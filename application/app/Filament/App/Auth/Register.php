<?php

namespace App\Filament\App\Auth;

use App\Services\Integrations\AmoCrmWidgetEntry;
use App\Support\Auth\AccountEmail;
use App\Support\Filament\PanelRedirect;
use Filament\Auth\Http\Responses\Contracts\RegistrationResponse;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Livewire\Attributes\Locked;

class Register extends \Filament\Auth\Pages\Register
{
    #[Locked]
    public ?string $widget = null;

    public function mount(): void
    {
        $widget = request()->query('widget');
        if (AmoCrmWidgetEntry::configured($widget) && ! AmoCrmWidgetEntry::createsAccountOnInstall($widget)) {
            $this->widget = $widget;
        }
        if (Filament::auth()->check()) {
            redirect()->to(PanelRedirect::intendedOrDashboard(request()));

            return;
        }

        parent::mount();
    }

    public function register(): ?RegistrationResponse
    {
        $response = parent::register();
        if ($response && $this->widget) {
            session()->put('url.intended', AmoCrmWidgetEntry::url($this->widget));
        }

        return $response;
    }

    protected function getEmailFormComponent(): Component
    {
        return parent::getEmailFormComponent()
            ->rule(AccountEmail::rule())
            ->mutateStateForValidationUsing(fn (mixed $state): string => AccountEmail::normalize($state))
            ->dehydrateStateUsing(fn (mixed $state): string => AccountEmail::normalize($state));
    }
}
