<?php

namespace App\Services\Integrations;

use Illuminate\Support\Facades\Context;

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

    public static function label(string $widget): string
    {
        return config("widget_lifecycle.labels.{$widget}") ?? config("integrations.definitions.{$widget}.title", ucfirst($widget));
    }

    public static function url(string $widget): string
    {
        return route('filament.app.widgets.start', ['widget' => $widget]);
    }

    public static function loginUrl(string $widget): string
    {
        return route('filament.app.auth.login', ['widget' => $widget]);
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

    /** The slug travels with the reset notification, including queued delivery. */
    public static function withPasswordLink(string $widget, callable $send): mixed
    {
        return Context::scope($send, hidden: ['amo_widget_password' => $widget]);
    }

    public static function passwordLinkParameters(): array
    {
        $widget = Context::getHidden('amo_widget_password');

        return self::configured($widget) ? ['widget' => $widget] : [];
    }
}
