<?php

namespace App\Providers;

use App\Mail\PasswordResetLink;
use App\Services\Integrations\AmoCrmWidgetEntry;
// use Illuminate\Support\Facades\Gate;
use Filament\Facades\Filament;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        //
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        ResetPassword::createUrlUsing(
            fn ($user, string $token): string => Filament::getPanel('app')->getResetPasswordUrl($token, $user, AmoCrmWidgetEntry::passwordLinkParameters()),
        );

        ResetPassword::toMailUsing(function ($user, string $token): PasswordResetLink {
            return (new PasswordResetLink(
                user: $user,
                url: Filament::getPanel('app')->getResetPasswordUrl($token, $user, AmoCrmWidgetEntry::passwordLinkParameters()),
                expiresInMinutes: (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire'),
            ))->to($user->getEmailForPasswordReset());
        });
    }
}
