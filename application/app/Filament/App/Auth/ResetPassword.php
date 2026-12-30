<?php

namespace App\Filament\App\Auth;

use App\Services\Integrations\AmoCrmWidgetEntry;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;
use SensitiveParameter;

class ResetPassword extends \Filament\Auth\Pages\PasswordReset\ResetPassword
{
    #[Locked]
    public ?string $widget = null;

    #[Locked]
    public bool $welcome = false;

    public function mount(?string $email = null, #[SensitiveParameter] ?string $token = null): void
    {
        parent::mount($email, $token);

        $widget = request()->query('widget');
        $this->widget = AmoCrmWidgetEntry::configured($widget) ? $widget : null;
        $this->welcome = request()->boolean('welcome');
    }

    public function getTitle(): string|Htmlable
    {
        return $this->welcome ? 'Задайте пароль для Clever' : parent::getTitle();
    }

    public function getHeading(): string|Htmlable|null
    {
        return $this->welcome ? $this->getTitle() : parent::getHeading();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->welcome
            ? 'После этого войдите с указанной почтой и новым паролем, чтобы открыть настройки виджета.'
            : parent::getSubheading();
    }

    public function getResetPasswordFormAction(): Action
    {
        $action = parent::getResetPasswordFormAction();

        return $this->welcome ? $action->label('Задать пароль') : $action;
    }

    public function resetPassword(): ?PasswordResetResponse
    {
        $response = parent::resetPassword();
        if ($response && $this->widget) {
            AmoCrmWidgetEntry::rememberDestination($this->widget);
        }

        return $response;
    }
}
