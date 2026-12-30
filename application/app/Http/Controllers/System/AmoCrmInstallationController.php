<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Integrations\AmoCrmInstallationStatus;
use App\Services\Integrations\AmoCrmWidgetEntry;
use App\Services\Integrations\IntegrationReturnTarget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class AmoCrmInstallationController extends Controller
{
    public function __invoke(Request $request, string $token, AmoCrmInstallationStatus $statuses)
    {
        $status = $statuses->get($token);
        $state = $status['status'] ?? 'expired';
        $widget = (string) ($status['widget'] ?? '');
        $headers = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'];

        if ($state === 'completed') {
            $ownerId = (int) ($status['user_id'] ?? 0);
            $target = app(IntegrationReturnTarget::class)->forUser($ownerId, $widget);
            $browserUser = $request->user();
            $widgetEntry = AmoCrmWidgetEntry::configured($widget);
            $checkOwner = $widgetEntry || $widget === 'workflows' || ($status['created_user'] ?? false);
            if ($target === null) {
                $state = 'unavailable';
            } elseif ($checkOwner && $browserUser && (int) $browserUser->getAuthIdentifier() !== $ownerId) {
                $state = 'account_conflict';
            } elseif (! $browserUser && ($owner = $this->welcomeOwner($status))) {
                AmoCrmWidgetEntry::rememberOwner($widget, $ownerId);
                $request->session()->put('url.intended', $widgetEntry ? AmoCrmWidgetEntry::url($widget) : $target);
                [$name, $domain] = explode('@', $owner->email, 2);
                $delivery = $request->session()->get("amo_welcome.{$token}");

                return response()->view('integrations.amocrm-welcome', [
                    'widgetLabel' => config('widget_lifecycle.labels.'.$widget),
                    'maskedEmail' => (mb_strlen($name) > 1 ? mb_substr($name, 0, 1) : '').'***@'.$domain,
                    'resendUrl' => route('amocrm.installation.resend', ['token' => $token]),
                    'sent' => $request->session()->get("amo_welcome_sent.{$token}", $status['welcome_sent'] ?? false),
                    'resent' => $delivery === Password::RESET_LINK_SENT,
                    'throttled' => $delivery === Password::RESET_THROTTLED,
                ], 200, $headers);
            } elseif ($widgetEntry && ! $browserUser) {
                AmoCrmWidgetEntry::rememberOwner($widget, $ownerId);
                AmoCrmWidgetEntry::rememberDestination($widget);

                return redirect()->route('filament.app.auth.login')->withHeaders($headers);
            } elseif ($widget === 'workflows' && ! $browserUser) {
                return redirect()->setIntendedUrl(route('amocrm.installation.status', ['token' => $token]))
                    ->route('filament.app.auth.login')->withHeaders($headers);
            } else {
                return redirect()->to($target)->withHeaders($headers);
            }
        }

        if ($state === 'pending' && now()->timestamp - (int) ($status['started_at'] ?? 0) > 120) {
            $state = 'delayed';
        }

        return response()->view('integrations.amocrm-installation', [
            'state' => $state,
            'widgetLabel' => config('widget_lifecycle.labels.'.$widget, ''),
            'dashboardUrl' => route('filament.app.pages.dashboard'),
            'refreshUrl' => route('amocrm.installation.status', ['token' => $token]),
        ], $state === 'account_conflict' ? 409 : 200, $headers);
    }

    public function resend(Request $request, string $token, AmoCrmInstallationStatus $statuses): RedirectResponse
    {
        $status = $statuses->get($token);
        $owner = $this->welcomeOwner($status);
        $widget = $status['widget'] ?? '';
        abort_unless(! $request->user() && $owner
            && AmoCrmWidgetEntry::expectedOwner($widget) === (int) $owner->id
            && app(IntegrationReturnTarget::class)->forUser($owner->id, $widget), 403);

        $delivery = AmoCrmWidgetEntry::sendWelcome($owner, $widget);
        if ($delivery !== Password::RESET_THROTTLED) {
            $request->session()->put("amo_welcome_sent.{$token}", $delivery === Password::RESET_LINK_SENT);
        }

        return redirect()->route('amocrm.installation.status', ['token' => $token], 303)
            ->with("amo_welcome.{$token}", $delivery)
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function welcomeOwner(?array $status): ?User
    {
        if (($status['status'] ?? null) !== 'completed' || ($status['created_user'] ?? false) !== true
            || ! isset($status['welcome_version'])) {
            return null;
        }

        $owner = User::query()->where('active', true)->find($status['user_id']);

        return $owner && $status['welcome_version'] === AmoCrmWidgetEntry::welcomeVersion($owner) ? $owner : null;
    }
}
