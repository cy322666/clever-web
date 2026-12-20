<?php

namespace App\Filament\App\Auth;

use App\Services\Integrations\AmoCrmWidgetEntry;
use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse;
use Livewire\Attributes\Locked;
use SensitiveParameter;

class ResetPassword extends \Filament\Auth\Pages\PasswordReset\ResetPassword
{
    #[Locked]
    public ?string $widget = null;

    public function mount(?string $email = null, #[SensitiveParameter] ?string $token = null): void
    {
        parent::mount($email, $token);

        $widget = request()->query('widget');
        $this->widget = AmoCrmWidgetEntry::configured($widget) ? $widget : null;
    }

    public function resetPassword(): ?PasswordResetResponse
    {
        $response = parent::resetPassword();
        if ($response && $this->widget) {
            $this->redirect(AmoCrmWidgetEntry::loginUrl($this->widget));

            return null;
        }

        return $response;
    }
}
