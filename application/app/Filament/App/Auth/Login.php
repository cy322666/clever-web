<?php

namespace App\Filament\App\Auth;

use App\Services\Integrations\AmoCrmWidgetEntry;
use App\Support\Filament\PanelRedirect;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Log;

class Login extends \Filament\Auth\Pages\Login
{
    public function mount(): void
    {
        Log::debug(__METHOD__);

        // Legacy widget links only specify where to go after sign-in.
        $widget = request()->query('widget');
        if (AmoCrmWidgetEntry::configured($widget)) {
            AmoCrmWidgetEntry::rememberDestination($widget);
        }

        if (Filament::auth()->check()) {
            redirect()->to(PanelRedirect::intendedOrDashboard(request()));

            return;
        }

        parent::mount();
    }
}
