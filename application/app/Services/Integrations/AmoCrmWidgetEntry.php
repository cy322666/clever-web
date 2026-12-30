<?php

namespace App\Services\Integrations;

use App\Models\User;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;

class AmoCrmWidgetEntry
{
    public static function configured(mixed $widget): bool
    {
        return is_string($widget) && preg_match('/^[a-z0-9][a-z0-9-]*$/D', $widget)
            && filled(config("services.amocrm.widgets.{$widget}.client_id"))
            && is_array(config("integrations.definitions.{$widget}"));
    }

    public static function createsAccountOnInstall(string $widget): bool
    {
        return (bool) config("integrations.definitions.{$widget}.marketplace_creates_account", true);
    }

    public static function url(string $widget): string
    {
        return route('filament.app.widgets.start', ['widget' => $widget]);
    }

    public static function rememberDestination(string $widget): void
    {
        session()->put('url.intended', self::url($widget));
    }

    /** Keep the signed-in owner check across the installation callback and login. */
    public static function rememberOwner(string $widget, int $ownerId): void
    {
        session()->put("amo_widget_owners.{$widget}", ['id' => $ownerId, 'expires' => now()->addHour()->timestamp]);
    }

    public static function expectedOwner(string $widget): ?int
    {
        $context = session("amo_widget_owners.{$widget}");

        return ($context['expires'] ?? 0) > now()->timestamp ? $context['id'] : null;
    }

    /** Invalidate the installation prompt as soon as the initial password or address changes. */
    public static function welcomeVersion(User $user): string
    {
        return hash('sha256', $user->getEmailForPasswordReset()."\0".$user->getAuthPassword());
    }

    public static function sendWelcome(User $user, string $widget): string
    {
        try {
            $status = self::withPasswordLink($widget, fn () => Password::sendResetLink([
                'id' => $user->getKey(),
                'email' => $user->getEmailForPasswordReset(),
            ]));
            if (! in_array($status, [Password::RESET_LINK_SENT, Password::RESET_THROTTLED], true)) {
                Log::warning('amocrm.widget.install welcome email failed', ['user_id' => $user->id, 'status' => $status]);
            }

            return $status;
        } catch (\Throwable $exception) {
            Log::warning('amocrm.widget.install welcome email failed', [
                'user_id' => $user->id,
                'exception_class' => $exception::class,
            ]);

            return 'failed';
        }
    }

    /** The slug travels with the reset notification, including queued delivery. */
    public static function withPasswordLink(string $widget, callable $send): mixed
    {
        return Context::scope($send, hidden: ['amo_widget_password' => $widget]);
    }

    public static function passwordLinkParameters(): array
    {
        $widget = Context::getHidden('amo_widget_password');

        if (! is_string($widget) || $widget === '') {
            return [];
        }

        return self::configured($widget) ? ['widget' => $widget, 'welcome' => 1] : ['welcome' => 1];
    }
}
