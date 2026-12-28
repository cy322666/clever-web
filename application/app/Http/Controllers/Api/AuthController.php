<?php

namespace App\Http\Controllers\Api;

use App\Support\ErrorMessage;
use App\Http\Controllers\Controller;
use App\Jobs\Integrations\CompleteAmoCrmWidgetInstallation;
use App\Mail\AmoDisconnected;
use App\Mail\SignUp;
use App\Mail\SignUpWidget;
use App\Models\Core\Account;
use App\Models\User;
use App\Support\Auth\AccountEmail;
use App\Services\amoCRM\Client;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Core\PlatformTechnicalMonitor;
use App\Services\Distribution\WidgetConnection as DistributionConnection;
use App\Services\Integrations\AmoCrmWidgetEntry;
use App\Services\Integrations\AmoCrmWidgetLifecycleTelegramNotifier;
use App\Services\Integrations\IntegrationProvisioningService;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AuthController extends Controller
{
    public function installAdesk(Request $request)
    {
        return $this->installWidgetWithBrowserReturn($request, 'adesk', 'adesk');
    }

    public function offAdesk(Request $request)
    {
        return $this->disconnectWidget($request, 'adesk', 'adesk');
    }

    public function installFlow(Request $request)
    {
        return $this->installWidgetWithBrowserReturn($request, 'workflows', 'flow');
    }

    public function installExcel(Request $request)
    {
        return $this->installWidgetWithBrowserReturn($request, 'import-excel', 'excel');
    }

    public function installYclients(Request $request)
    {
        return $this->installWidgetWithBrowserReturn($request, 'yclients', 'yclients');
    }

    public function installDistribution(Request $request): RedirectResponse
    {
        return $this->redirect($request, 'distribution');
    }

    public function offDistribution(Request $request)
    {
        return $this->disconnectWidget($request, 'distribution', 'distribution');
    }

    public function installContactMerge(Request $request)
    {
        return $this->installWidgetWithBrowserReturn($request, 'contact-merge', 'contact-merge');
    }

    public function offContactMerge(Request $request)
    {
        return $this->disconnectWidget($request, 'contact-merge', 'contact-merge');
    }

    public function installFinder(Request $request)
    {
        return $this->installWidgetWithBrowserReturn($request, 'finder', 'finder');
    }

    public function installSqns(Request $request)
    {
        return $this->installWidgetWithBrowserReturn($request, 'sqns', 'sqns');
    }

    private function installWidgetWithBrowserReturn(Request $request, string $widget, string $callback)
    {
        if (! $request->isMethod('GET') || $request->expectsJson()) {
            return $this->installWidgetFromAmoCrm($request, $widget, $callback);
        }

        $statuses = app(\App\Services\Integrations\AmoCrmInstallationStatus::class);
        $token = null;

        try {
            $token = $statuses->start($widget);
            $response = $this->installWidgetFromAmoCrm($request, $widget, $callback, $token);
            if ($response->getStatusCode() !== 202) {
                $statuses->put($token, ['status' => 'failed', 'widget' => $widget]);
            }
        } catch (Throwable $exception) {
            report($exception);

            try {
                if ($token !== null) {
                    $statuses->put($token, ['status' => 'failed', 'widget' => $widget]);
                }
            } catch (Throwable) {
                $token = null;
            }

            if ($token === null) {
                return response()->view('errors.server', [
                    'statusCode' => 503, 'locale' => app()->getLocale(),
                    'backUrl' => route('filament.app.pages.dashboard'),
                ], 503, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
            }
        }

        return redirect()->route('amocrm.installation.status', ['token' => $token], 303)
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function installWidgetFromAmoCrm(Request $request, string $widget, string $callback, ?string $completionToken = null): \Illuminate\Http\JsonResponse
    {
        $this->logWidgetLifecycleCallback($callback, 'install', $request);

        $authorizationCode = trim((string) $request->input('code', ''));
        $referer = trim((string) $request->input('referer', ''));

        if ($authorizationCode === '' || $referer === '') {
            Log::warning("amocrm.{$callback}.install rejected", [
                'code_received' => $authorizationCode !== '',
                'referer_received' => $referer !== '',
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Отсутствуют данные авторизации amoCRM.',
            ], 422);
        }

        try {
            $state = (string) $request->input('state', '');
            $platformUserId = match ($widget) {
                'adesk' => \App\Services\Payments\Adesk\Installation::owner($state),
                'finder' => app(\App\Services\Finder\InstallationContext::class)->userId($state),
                'workflows' => app(\App\Services\Workflows\WorkflowAmoCrmInstallationContext::class)->consume($state),
                default => null,
            };
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return response()->json(['ok' => false, 'message' => ErrorMessage::forDisplay($exception->getMessage(), 422)], 422);
        }

        CompleteAmoCrmWidgetInstallation::dispatch(
            Crypt::encryptString($authorizationCode),
            $referer,
            $widget,
            $completionToken,
            $platformUserId,
        );

        return response()->json(['ok' => true, 'status' => 'queued'], 202);
    }

    public function offFlow(Request $request)
    {
        return $this->disconnectWidget($request, 'flow', 'workflows');
    }

    public function offExcel(Request $request)
    {
        return $this->disconnectWidget($request, 'excel', 'import-excel');
    }

    public function offYclients(Request $request)
    {
        return $this->disconnectWidget($request, 'yclients', 'yclients');
    }

    public function offFinder(Request $request)
    {
        return $this->disconnectWidget($request, 'finder', 'finder');
    }

    public function offSqns(Request $request)
    {
        $clientId = trim((string) (config('services.amocrm.widgets.sqns.client_id')
            ?: config('services.amocrm.client_id')));
        $clientSecret = trim((string) (config('services.amocrm.widgets.sqns.client_secret')
            ?: config('services.amocrm.client_secret')));
        $hookClientId = trim((string) $request->input('client_uuid', $request->input('client_id', '')));
        $accountId = (int) $request->input('account_id', 0);
        $signature = trim((string) $request->input('signature', ''));
        $expectedSignature = $clientId !== '' && $clientSecret !== '' && $accountId > 0
            ? hash_hmac('sha256', $clientId.'|'.$accountId, $clientSecret)
            : '';

        if (
            $hookClientId === ''
            || $hookClientId !== $clientId
            || $signature === ''
            || $expectedSignature === ''
            || ! hash_equals($expectedSignature, $signature)
        ) {
            Log::warning('amocrm.sqns.off rejected', [
                'account_id' => $accountId > 0 ? $accountId : null,
                'client_id_received' => $hookClientId !== '',
                'client_id_matches' => $hookClientId !== '' && $hookClientId === $clientId,
                'signature_received' => $signature !== '',
                'credentials_configured' => $clientId !== '' && $clientSecret !== '',
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Некорректный запрос на отключение виджета amoCRM.',
            ], 403);
        }

        $this->logWidgetLifecycleCallback('sqns', 'off', $request);

        return $this->off($request, 'sqns');
    }

    private function disconnectWidget(
        Request $request,
        string $callback,
        string $widget,
    ): \Illuminate\Http\JsonResponse
    {
        $response = $this->off($request, $widget);
        $this->logWidgetLifecycleCallback($callback, 'off', $request);

        return $response;
    }

    private function notifyWidgetLifecycle(
        string $event,
        string $widget,
        Request $request,
        array $context = [],
    ): void {
        app(AmoCrmWidgetLifecycleTelegramNotifier::class)->notify(
            $event,
            $widget,
            $request->all(),
            array_merge([
                'referer' => (string) $request->input('referer', $request->header('referer', '')),
            ], $context),
        );
    }

    private function logWidgetLifecycleCallback(string $callback, string $event, Request $request): void
    {
        $payload = $request->all();
        if (in_array($callback, ['adesk', 'contact-merge'], true)) {
            $payload = $request->only(['code', 'account_id', 'client_uuid', 'from_widget', 'signature']);
        }
        if (in_array($callback, ['finder', 'flow'], true) && isset($payload['state'])) {
            $payload['state'] = '[received]';
        }
        $authorizationCode = trim((string) data_get($payload, 'code', ''));

        if ($authorizationCode !== '') {
            data_set($payload, 'code', '[received]');
        }

        if (trim((string) data_get($payload, 'signature', '')) !== '') {
            data_set($payload, 'signature', '[received]');
        }

        Log::info("amocrm.{$callback}.{$event} received", [
            'method' => $request->method(),
            'content_type' => $request->header('content-type'),
            'payload' => $payload,
            'code_received' => $authorizationCode !== '',
            'code_sha256' => $authorizationCode !== '' ? hash('sha256', $authorizationCode) : null,
            'referer' => (string) $request->input('referer', $request->header('referer', '')),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    // обычная установка
    public function redirect(Request $request, ?string $forcedWidget = null): RedirectResponse
    {
        if ($forcedWidget === null && \App\Services\ContactMerge\SharedAuthorization::isCallback($request)) {
            // The shared redirect is an API route. Restore the cabinet session only for this flow.
            return app(\Illuminate\Pipeline\Pipeline::class)->send($request)->through([
                \App\Http\Middleware\EncryptCookies::class,
                \Illuminate\Session\Middleware\StartSession::class,
            ])->then(fn (Request $callback) => app(\App\Services\ContactMerge\SharedAuthorization::class)->complete($callback));
        }
        $fallbackRedirect = route('filament.app.pages.dashboard', [], false);

        try {
            $oauthState = $this->decodeOauthState((string) $request->state);

            $user = User::query()
                ->where('uuid', $oauthState['user_uuid'])
                ->first();

            if (! $user instanceof User) {
                return $this->oauthErrorRedirect($request, 'Пользователь не найден.', 404, $fallbackRedirect);
            }

            $widget = Account::normalizeWidget(
                $forcedWidget ?? (string) ($oauthState['widget'] ?? Account::DEFAULT_WIDGET)
            );

            if (! \App\Models\App::allowsWidget($widget, $user)) {
                return $this->oauthErrorRedirect($request, 'Виджет в разработке.', 403, $fallbackRedirect);
            }

            if ($widget !== Account::DEFAULT_WIDGET && ! is_array(config("integrations.definitions.{$widget}"))) {
                return $this->oauthErrorRedirect($request, 'Интеграция больше не поддерживается.', 404, $fallbackRedirect);
            }

            // A shared connection may be used for reading, but must never receive this widget's grant.
            $account = $widget === 'distribution'
                ? $user->accounts()->firstOrNew(['widget' => $widget])
                : $user->resolveAmoAccountForWidget($widget, true);

            if (! $account instanceof Account) {
                return $this->oauthErrorRedirect(
                    $request,
                    'Слот amoCRM для виджета не найден.',
                    422,
                    $fallbackRedirect
                );
            }

            $useSharedConnector = $this->shouldUseSharedAmoConnector($widget, $account);
            $sharedConnector = $useSharedConnector
                ? $this->resolveSharedConnectorConfig($user, $account)
                : null;
            $expectedWidgetClientId = $useSharedConnector
                ? ''
                : (string) config('services.amocrm.widgets.'.$widget.'.client_id', '');
            $incomingClientId = trim((string) $request->input('client_id', ''));
            if (Account::requiresDedicatedConnectorForWidget($widget) && trim($expectedWidgetClientId) === '') {
                return $this->oauthErrorRedirect(
                    $request, 'Не настроен client_id для выбранного виджета.', 422, $fallbackRedirect
                );
            }
            $globalClientId = $useSharedConnector
                ? (string) ($sharedConnector['client_id'] ?? '')
                : (string) config('services.amocrm.client_id', '');
            if ($useSharedConnector) {
                $resolvedClientId = $globalClientId !== ''
                    ? $globalClientId
                    : ((string) $account->client_id !== '' ? (string) $account->client_id : $incomingClientId);
            } elseif (Account::requiresDedicatedConnectorForWidget($widget)) {
                $resolvedClientId = $expectedWidgetClientId;
            } else {
                $resolvedClientId = $incomingClientId !== ''
                    ? $incomingClientId
                    : ($expectedWidgetClientId !== ''
                        ? $expectedWidgetClientId
                        : ((string) $account->client_id !== '' ? (string) $account->client_id : $globalClientId));
            }

            if (
                ! $useSharedConnector
                && $widget !== Account::DEFAULT_WIDGET
                && $expectedWidgetClientId !== ''
                && $incomingClientId !== ''
                && $incomingClientId !== $expectedWidgetClientId
            ) {
                return $this->oauthErrorRedirect(
                    $request,
                    'Подключение выполнено через другой amoCRM widget. Откройте подключение заново из нужной интеграции.',
                    422,
                    $fallbackRedirect
                );
            }

            if ($resolvedClientId === '') {
                return $this->oauthErrorRedirect(
                    $request,
                    'Не настроен client_id для выбранного виджета.',
                    422,
                    $fallbackRedirect
                );
            }

            $oauthConfig = $this->resolveOauthConfigForWidget($widget, $user, $account);
            if (Account::requiresDedicatedConnectorForWidget($widget)
                && trim((string) $oauthConfig['redirect_uri']) === '') {
                return $this->oauthErrorRedirect(
                    $request, 'Не настроен redirect_uri для выбранного виджета.', 422, $fallbackRedirect
                );
            }
            if ((string) $oauthConfig['client_secret'] === '') {
                return $this->oauthErrorRedirect(
                    $request,
                    'Не настроен client_secret для выбранного виджета.',
                    422,
                    $fallbackRedirect
                );
            }

            $amoDomain = $this->extractAmoDomainParts((string) $request->input('referer', ''));
            $primaryUserDomain = $this->getUserPrimaryAmoDomain($user);
            $parsedSubdomain = $amoDomain['subdomain'] ? Str::lower((string) $amoDomain['subdomain']) : null;

            $accountSubdomain = $account->subdomain ? Str::lower((string) $account->subdomain) : null;

            if (! filled($account->refresh_token) && ! filled($account->access_token)) {
                // For first connect do not trust stale subdomain in widget slot.
                $accountSubdomain = null;
            }

            if (
                $parsedSubdomain
                && $primaryUserDomain['subdomain']
                && $parsedSubdomain !== $primaryUserDomain['subdomain']
                && ! Account::allowsDifferentAmoDomain($widget, $parsedSubdomain)
            ) {
                Log::warning('amocrm.redirect blocked by single-domain guard', [
                    'user_id' => $user->id,
                    'current_subdomain' => $primaryUserDomain['subdomain'],
                    'incoming_subdomain' => $parsedSubdomain,
                    'widget' => $widget,
                ]);

                return $this->oauthErrorRedirect(
                    $request,
                    $this->amoDomainMismatchMessage($primaryUserDomain['subdomain'], $parsedSubdomain),
                    422,
                    $fallbackRedirect
                );
            }

            $subdomain = $parsedSubdomain
                ?? $primaryUserDomain['subdomain']
                ?? $accountSubdomain;
            $zone = ($amoDomain['zone'] ? Str::lower((string) $amoDomain['zone']) : null)
                ?? $primaryUserDomain['zone']
                ?? ($account->zone ? Str::lower((string) $account->zone) : null);

            if (! $subdomain) {
                return $this->oauthErrorRedirect(
                    $request,
                    'Не удалось определить домен amoCRM. Подключите amoCRM с основного аккаунта или укажите корректный домен клиента.',
                    422,
                    $fallbackRedirect
                );
            }

            $candidateSubdomains = array_values(array_unique(array_filter([
                $parsedSubdomain,
                $primaryUserDomain['subdomain'],
                $accountSubdomain,
            ])));

            $amoApi = null;
            $exchangeErrors = [];

            foreach ($candidateSubdomains as $candidateSubdomain) {
                $subdomainValidationError = $this->validateAmoSubdomainAllowedForUser(
                    $user,
                    $candidateSubdomain,
                    $widget,
                );
                if ($subdomainValidationError !== null) {
                    $exchangeErrors[] = $candidateSubdomain.': '.$subdomainValidationError;

                    continue;
                }

                if ($widget === 'distribution') {
                    $account = DistributionConnection::connect(
                        $user, (string) $request->input('code', ''), $candidateSubdomain, $zone ?: 'ru',
                    );
                    $amoApi = new Client($account);
                    break;
                }

                if ($widget === 'workflows') {
                    \App\Services\Workflows\WorkflowConnectionAccess::prepareForAuthorization($account);
                }
                if ($widget === 'import-excel') {
                    \App\Services\ImportExcel\ExcelConnectionAccess::prepareForAuthorization($account);
                }
                if ($widget === 'sqns') {
                    \App\Services\Sqns\AmoCrmConnectionAccess::prepareForAuthorization($account);
                }
                $account->code = (string) $request->input('code', '');
                $account->widget = $widget;
                if (in_array($widget, ['yclients', 'sqns'], true)) {
                    $account->oauth_connector = $useSharedConnector
                        ? Account::CONNECTOR_SHARED
                        : Account::CONNECTOR_WIDGET;
                }
                $account->zone = $zone ?? $account->zone;
                $account->client_id = $resolvedClientId;
                $account->subdomain = $candidateSubdomain;
                $account->redirect_uri = (string) $oauthConfig['redirect_uri'];
                $account->client_secret = (string) $oauthConfig['client_secret'];
                $account->save();

                Log::info('amocrm.redirect exchange start', [
                    'user_id' => $user->id,
                    'widget' => $widget,
                    'account_id' => $account->id,
                    'selected_subdomain' => $account->subdomain,
                    'selected_zone' => $account->zone,
                    'referer' => (string) $request->input('referer', ''),
                    'parsed_subdomain' => $parsedSubdomain,
                    'primary_user_subdomain' => $primaryUserDomain['subdomain'],
                    'account_subdomain' => $accountSubdomain,
                    'candidates' => $candidateSubdomains,
                ]);

                try {
                    $amoApi = (new Client($account->refresh()));

                    if (! $amoApi->checkAuth()) {
                        $amoApi->init();
                    }

                    $account->active = $amoApi->auth;
                    $account->save();

                    if ($amoApi->auth) {
                        break;
                    }

                    $exchangeErrors[] = $candidateSubdomain.': auth=false';
                } catch (Throwable $exchangeException) {
                    $exchangeErrors[] = $candidateSubdomain.': '.$exchangeException->getMessage();
                }
            }

            if (! $amoApi || ! $amoApi->auth) {
                return $this->oauthErrorRedirect(
                    $request,
                    'Не удалось завершить подключение amoCRM. '.implode(' | ', array_slice($exchangeErrors, 0, 3)),
                    422,
                    $fallbackRedirect
                );
            }

            Log::info('amocrm.redirect success', [
                'user_id' => $user->id,
                'widget' => $widget,
                'account_id' => $account->id,
                'subdomain' => $account->subdomain,
                'zone' => $account->zone,
                'active' => $account->active,
            ]);

            $this->notifyWidgetLifecycle('install', $widget, $request, [
                'user_email' => $user->email,
                'account_id' => $account->amo_account_id,
                'referer' => $account->subdomain,
                'client_id' => $account->client_id,
            ]);

            app(WidgetSubscriptionAccessService::class)->ensureTrialForWidget(
                $user,
                $widget,
                (int) config("integrations.definitions.{$widget}.trial_days", 7),
            );

            try {
                Artisan::call('app:sync', ['account' => $account->id]);
            } catch (Throwable $syncError) {
                Log::warning('amocrm.redirect sync failed', [
                    'user_id' => $user->id,
                    'widget' => $widget,
                    'account_id' => $account->id,
                    'error' => $syncError->getMessage(),
                ]);
            }

            $oauthResultMessage = $amoApi->auth
                ? 'Интеграция с amoCRM подключена.'
                : 'Подключение с amoCRM не завершено.';

            $this->sendOauthResultNotification($user, $widget, $amoApi->auth, $oauthResultMessage);

            if ($amoApi->auth) {
                app(PlatformTechnicalMonitor::class)->amoConnected($user, $account, $widget, $oauthResultMessage);
            } else {
                app(PlatformTechnicalMonitor::class)->amoConnectionFailed($user, $widget, $oauthResultMessage);
            }

            Mail::to($user->email)->queue(new SignUp($user));

            $redirectPath = app(\App\Services\Integrations\IntegrationReturnTarget::class)->forUser((int) $user->id, $widget)
                ?? $this->sanitizeRelativeRedirect($request->input('uri'), $fallbackRedirect);

            return redirect()
                ->to(
                    $this->appendQuery($redirectPath, [
                        'amocrm_auth' => $amoApi->auth ? 'success' : 'error',
                        'amocrm_auth_message' => $amoApi->auth
                            ? 'amoCRM успешно подключена.'
                            : 'Подключение amoCRM не завершено.',
                    ])
                );
        } catch (Throwable $e) {
            if ($e instanceof \App\Exceptions\AmoCrmOwnershipConflict) {
                return $this->oauthErrorRedirect(
                    $request,
                    'Эта amoCRM уже связана с другим аккаунтом платформы. Автоматическая перепривязка запрещена.',
                    409,
                    $fallbackRedirect,
                    $e,
                );
            }

            if ($e instanceof HttpExceptionInterface) {
                return $this->oauthErrorRedirect(
                    $request,
                    $e->getMessage() !== '' ? $e->getMessage() : 'Не удалось завершить подключение amoCRM.',
                    $e->getStatusCode(),
                    $fallbackRedirect,
                    $e
                );
            }

            return $this->oauthErrorRedirect(
                $request,
                'Не удалось завершить подключение amoCRM. '.ErrorMessage::forDisplay($e->getMessage()),
                500,
                $fallbackRedirect,
                $e
            );
        }
    }

    public function widget(Request $request, IntegrationProvisioningService $provisioning): RedirectResponse
    {
        $query = $request->getQueryString(); // "amp;email=...%22&widget=tilda" или уже частично декод

        $query = urldecode($query);          // %xx -> символы
        $query = html_entity_decode($query); // &amp; -> &
        $query = str_replace('amp;', '', $query); // ключ amp;email -> email

        parse_str($query, $params);

        $widget = is_string($params['widget'] ?? null) ? strtolower(trim($params['widget'])) : '';
        abort_if(\App\Models\App::inDevelopment($widget), 403);

        if (AmoCrmWidgetEntry::configured($widget)) {
            return redirect()->to(AmoCrmWidgetEntry::url($widget));
        }

        $rawEmail = $params['email'] ?? '';
        $email = AccountEmail::normalize(is_string($rawEmail) ? trim($rawEmail, "\"' \t\n\r\0\x0B") : '');
        if (! AccountEmail::isValid($email) || ! preg_match('/^[a-z0-9\-]+$/', $widget)) {
            abort(422, 'Invalid widget install payload.');
        }

        $resourceClass = (string) data_get(config("integrations.definitions.{$widget}"), 'resource', '');

        if ($resourceClass === '' || ! class_exists($resourceClass) || ! method_exists($resourceClass, 'getModel')) {
            abort(404, 'Widget integration is not supported.');
        }

        $user = User::query()
            ->where('email', $email)
            ->first();

        // Existing account: do not auto-login from external widget callback.
        if ($user) {
            return redirect()->to(
                app(\App\Services\Integrations\IntegrationReturnTarget::class)->forUser((int) $user->id, $widget)
                    ?? route('filament.app.auth.login')
            );
        }

        $pass = Str::random(10);
        $user = User::query()
            ->create([
                'name' => 'User '.$email,
                'email' => $email,
                'password' => Hash::make($pass),
            ]);

        // Отправляем пароль на почту.
        Mail::to($user->email)->queue(new SignUpWidget($user, $pass));

        $app = $provisioning->provisionAppForUser($user, $widget);

        if ($app) {
            $provisioning->ensureSettingForApp($app);
        }

        $redirectPath = $app
            ? route('integrations.open', ['app' => $app->id])
            : route('filament.app.pages.dashboard');

        $signedUrl = URL::temporarySignedRoute(
            'auto.login',
            now()->addMinutes(10),
            [
                'user' => $user->id,
                'redirect' => $redirectPath,
            ]
        );

        return redirect()->away($signedUrl);
    }

    public function form(Request $request)
    {
        Log::info(__METHOD__, $request->toArray());
    }

    // установка виджета
    public function install(Request $request)
    {
        Log::warning('install', $request->toArray());
    }

    // установка с ОР
    public function edtechindustry(Request $request)
    {
        Log::info(__METHOD__, $request->toArray());

        return response()->json(['ok' => true], 202);
    }

    public function off(Request $request, ?string $forcedWidget = null)
    {
        $verified = app(\App\Services\Integrations\AmoCrmOffSignature::class)->verify($request, $forcedWidget);
        $clientId = $verified['client_id'];
        $amoAccountId = $verified['account_id'];
        $accounts = app(\App\Services\Integrations\AmoCrmDisconnectService::class)
            ->disconnect($clientId, $amoAccountId, $forcedWidget);
        $subdomain = $accounts->first()?->subdomain;
        $referer = filled($subdomain)
            ? $subdomain.'.amocrm.'.($accounts->first()->zone ?: 'ru')
            : null;

        $mailPayloadByUser = [];

        foreach ($accounts as $account) {
            $user = $account->user;
            if ($user && filled($user->email)) {
                $userId = (int) $user->id;

                if (! isset($mailPayloadByUser[$userId])) {
                    $mailPayloadByUser[$userId] = [
                        'user' => $user,
                        'widgets' => [],
                        'subdomains' => [],
                    ];
                }

                $mailPayloadByUser[$userId]['widgets'][] = Account::normalizeWidget((string) $account->widget);
                if (filled($account->subdomain)) {
                    $mailPayloadByUser[$userId]['subdomains'][] = Str::lower((string) $account->subdomain);
                }
            }
        }

        $mailsQueued = 0;
        foreach ($mailPayloadByUser as $payload) {
            $widgets = array_values(array_unique($payload['widgets']));
            $subdomains = array_values(array_unique($payload['subdomains']));

            try {
                Mail::to($payload['user']->email)->queue(
                    new AmoDisconnected(
                        user: $payload['user'],
                        widgets: $widgets,
                        subdomains: $subdomains,
                    )
                );
                $mailsQueued++;
            } catch (Throwable $e) {
                Log::warning('amocrm.off: failed to queue disconnect email', [
                    'user_id' => $payload['user']->id ?? null,
                    'email' => $payload['user']->email ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('amocrm.off processed', [
            'widget' => $forcedWidget !== null ? Account::normalizeWidget($forcedWidget) : null,
            'client_id' => $clientId,
            'amo_account_id' => $amoAccountId,
            'subdomain' => $subdomain,
            'updated' => $accounts->count(),
            'mail_queued' => $mailsQueued,
        ]);

        $notificationWidget = Account::normalizeWidget((string) (
            $forcedWidget
            ?? $accounts->first()?->widget
            ?? Account::DEFAULT_WIDGET
        ));
        $this->notifyWidgetLifecycle('off', $notificationWidget, $request, [
            'user_email' => $accounts->first()?->user?->email,
            'account_id' => $amoAccountId,
            'referer' => $referer,
            'client_id' => $clientId,
            'updated' => $accounts->count(),
        ]);

        return response()->json([
            'ok' => true,
            'updated' => $accounts->count(),
            'mail_queued' => $mailsQueued,
        ]);
    }

    private function sanitizeRelativeRedirect(mixed $redirect, string $fallback): string
    {
        $path = trim((string) $redirect);

        if ($path === '') {
            return $fallback;
        }

        if (filter_var($path, FILTER_VALIDATE_URL)) {
            $parsed = parse_url($path);
            $host = isset($parsed['host']) ? Str::lower((string) $parsed['host']) : '';
            $appHost = Str::lower((string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?? ''));
            $requestHost = Str::lower((string) request()->getHost());

            if ($host !== '' && ($host === $appHost || $host === $requestHost)) {
                $relative = (string) ($parsed['path'] ?? '/');
                $query = (string) ($parsed['query'] ?? '');
                $fragment = (string) ($parsed['fragment'] ?? '');

                if (! str_starts_with($relative, '/')) {
                    $relative = '/'.ltrim($relative, '/');
                }

                if ($query !== '') {
                    $relative .= '?'.$query;
                }

                if ($fragment !== '') {
                    $relative .= '#'.$fragment;
                }

                return $relative;
            }
        }

        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $fallback;
        }

        return $path;
    }

    private function oauthErrorRedirect(
        Request $request,
        string $message,
        int $status = 422,
        ?string $fallback = null,
        ?Throwable $e = null,
    ): RedirectResponse {
        $fallbackPath = $fallback ?: route('filament.app.pages.dashboard', [], false);
        $redirectPath = $this->sanitizeRelativeRedirect($request->input('uri'), $fallbackPath);

        Log::warning('amocrm.redirect failed', [
            'status' => $status,
            'message' => $message,
            'user_uuid' => $request->input('state'),
            'uri' => $request->input('uri'),
            'safe_uri' => $redirectPath,
            'client_id' => $request->input('client_id'),
            'referer' => $request->input('referer'),
            'exception' => $e?->getMessage(),
        ]);

        $message = ErrorMessage::forDisplay($message, $status);
        $context = $this->resolveOauthContextFromRequest($request);
        $this->sendOauthResultNotification(
            $context['user'],
            $context['widget'],
            false,
            $message
        );
        app(PlatformTechnicalMonitor::class)->amoConnectionFailed($context['user'], $context['widget'], $message);

        return redirect()
            ->to(
                $this->appendQuery($redirectPath, [
                    'amocrm_auth' => 'error',
                    'amocrm_auth_status' => $status,
                    'amocrm_auth_message' => $message,
                ])
            );
    }

    private function sendOauthResultNotification(?User $user, string $widget, bool $success, string $message): void
    {
        if (! $user) {
            return;
        }

        $widget = Account::normalizeWidget($widget);
        $widgetLabel = $widget === Account::DEFAULT_WIDGET ? 'platform' : $widget;

        try {
            $notification = FilamentNotification::make()
                ->title($success ? 'amoCRM подключена' : 'Ошибка подключения amoCRM')
                ->body(trim($message).PHP_EOL.'Виджет: '.$widgetLabel)
                ->persistent();

            if ($success) {
                $notification->success();
            } else {
                $notification->danger();
            }

            $notification->sendToDatabase($user);
        } catch (Throwable $e) {
            Log::warning('amocrm.oauth notification failed', [
                'user_id' => $user->id,
                'widget' => $widget,
                'success' => $success,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function resolveOauthContextFromRequest(Request $request): array
    {
        $widget = Account::DEFAULT_WIDGET;
        $user = null;

        try {
            $decoded = $this->decodeOauthState((string) $request->input('state', ''));
            $widget = Account::normalizeWidget((string) ($decoded['widget'] ?? Account::DEFAULT_WIDGET));
            $userUuid = (string) ($decoded['user_uuid'] ?? '');

            if ($userUuid !== '') {
                $user = User::query()
                    ->where('uuid', $userUuid)
                    ->first();
            }
        } catch (Throwable) {
            // ignore malformed state in fallback notification flow
        }

        return [
            'user' => $user instanceof User ? $user : null,
            'widget' => $widget,
        ];
    }

    private function getUserPrimaryAmoDomain(User $user): array
    {
        $accounts = Account::query()
            ->where('user_id', $user->id)
            ->whereNotNull('subdomain')
            ->where('subdomain', '<>', '')
            ->where(function ($query): void {
                $query->where('active', true)
                    ->orWhere(function ($query): void {
                        $query->whereNotNull('access_token')
                            ->where('access_token', '<>', '');
                    })
                    ->orWhere(function ($query): void {
                        $query->whereNotNull('refresh_token')
                            ->where('refresh_token', '<>', '');
                    });
            })
            ->orderByRaw('CASE WHEN widget = ? OR widget IS NULL THEN 0 ELSE 1 END', [Account::DEFAULT_WIDGET])
            ->orderByDesc('active')
            ->orderByDesc('id')
            ->get();

        $account = $accounts->first(fn (Account $account): bool =>
            ! Account::allowsDifferentAmoDomain($account->widget, $account->subdomain)
        ) ?? $accounts->first();

        if ($account) {
            $subdomain = Str::lower((string) $account->subdomain);

            return [
                'subdomain' => $subdomain !== '' ? $subdomain : null,
                'zone' => $account->zone ? Str::lower((string) $account->zone) : null,
            ];
        }

        return [
            'subdomain' => null,
            'zone' => null,
        ];
    }

    private function appendQuery(string $path, array $params): string
    {
        $query = http_build_query(array_filter($params, static fn ($value) => $value !== null && $value !== ''));
        if ($query === '') {
            return $path;
        }

        return $path.(str_contains($path, '?') ? '&' : '?').$query;
    }

    private function decodeOauthState(string $state): array
    {
        $state = trim($state);

        if ($state === '') {
            abort(422, 'Invalid oauth state.');
        }

        $normalized = strtr($state, '-_', '+/');
        $padding = strlen($normalized) % 4;
        if ($padding > 0) {
            $normalized .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($normalized, true);

        if ($decoded !== false) {
            $payload = json_decode($decoded, true);

            if (is_array($payload) && ! empty($payload['user_uuid'])) {
                return [
                    'user_uuid' => (string) $payload['user_uuid'],
                    'widget' => Account::normalizeWidget((string) ($payload['widget'] ?? Account::DEFAULT_WIDGET)),
                ];
            }
        }

        if (str_contains($state, '|')) {
            [$uuid, $widget] = array_pad(explode('|', $state, 2), 2, '');

            if ($uuid !== '') {
                return [
                    'user_uuid' => $uuid,
                    'widget' => Account::normalizeWidget($widget),
                ];
            }
        }

        return [
            'user_uuid' => $state,
            'widget' => Account::DEFAULT_WIDGET,
        ];
    }

    private function resolveOauthConfigForWidget(
        string $widget,
        ?User $user = null,
        ?Account $currentAccount = null
    ): array {
        if (Account::requiresDedicatedConnectorForWidget($widget)) {
            return [
                'client_secret' => trim((string) config('services.amocrm.widgets.'.$widget.'.client_secret', '')),
                'redirect_uri' => trim((string) config('services.amocrm.widgets.'.$widget.'.redirect_uri', '')),
            ];
        }

        if ($this->shouldUseSharedAmoConnector($widget, $currentAccount)) {
            if ($user instanceof User) {
                $shared = $this->resolveSharedConnectorConfig($user, $currentAccount);

                return [
                    'client_secret' => (string) ($shared['client_secret'] ?? ''),
                    'redirect_uri' => (string) ($shared['redirect_uri'] ?? ''),
                ];
            }

            return [
                'client_secret' => (string) config('services.amocrm.client_secret'),
                'redirect_uri' => (string) config('services.amocrm.redirect_uri'),
            ];
        }

        $prefix = 'services.amocrm.widgets.'.$widget.'.';

        $clientSecret = (string) config($prefix.'client_secret', '');
        $redirectUri = (string) config($prefix.'redirect_uri', '');

        if ($widget === 'yclients') {
            return ['client_secret' => $clientSecret, 'redirect_uri' => $redirectUri];
        }

        return [
            'client_secret' => $clientSecret !== ''
                ? $clientSecret
                : (string) config('services.amocrm.client_secret'),
            'redirect_uri' => $redirectUri !== ''
                ? $redirectUri
                : (string) config('services.amocrm.redirect_uri'),
        ];
    }

    private function shouldUseSharedAmoConnector(string $widget, ?Account $account = null): bool
    {
        return ($account ?? new Account)->usesSharedConnectorForWidget($widget);
    }

    private function resolveSharedConnectorConfig(User $user, ?Account $currentAccount = null): array
    {
        $sharedAccount = $this->resolveSharedSourceAccount($user, $currentAccount);

        return [
            'client_id' => $this->firstFilledString([
                (string) config('services.amocrm.client_id', ''),
                (string) ($sharedAccount?->client_id ?? ''),
                (string) ($currentAccount?->client_id ?? ''),
            ]),
            'client_secret' => $this->firstFilledString([
                (string) config('services.amocrm.client_secret', ''),
                (string) ($sharedAccount?->client_secret ?? ''),
                (string) ($currentAccount?->client_secret ?? ''),
            ]),
            'redirect_uri' => $this->firstFilledString([
                (string) config('services.amocrm.redirect_uri', ''),
                (string) ($sharedAccount?->redirect_uri ?? ''),
                (string) ($currentAccount?->redirect_uri ?? ''),
            ]),
        ];
    }

    private function resolveSharedSourceAccount(User $user, ?Account $exclude = null): ?Account
    {
        $query = $user->accounts()
            ->where(fn ($query) => $query->whereNull('widget')
                ->orWhereNotIn('widget', Account::dedicatedConnectorWidgets()))
            ->when(trim((string) config('services.amocrm.widgets.import-excel.client_id', '')) !== '',
                fn ($query) => $query->where('client_id', '<>', config('services.amocrm.widgets.import-excel.client_id')))
            ->whereNotNull('client_id')
            ->where('client_id', '<>', '')
            ->whereNotNull('client_secret')
            ->where('client_secret', '<>', '')
            ->whereNotNull('redirect_uri')
            ->where('redirect_uri', '<>', '')
            ->orderByRaw('CASE WHEN widget = ? OR widget IS NULL THEN 0 ELSE 1 END', [Account::DEFAULT_WIDGET])
            ->orderByDesc('active')
            ->orderByDesc('id');

        if ($exclude) {
            $query->where('id', '<>', $exclude->id);
        }

        return $query->first();
    }

    private function firstFilledString(array $values): string
    {
        foreach ($values as $value) {
            $trimmed = trim((string) $value);

            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return '';
    }

    private function extractAmoDomainParts(string $referer): array
    {
        $referer = trim($referer);

        if ($referer === '') {
            return ['subdomain' => null, 'zone' => null];
        }

        $host = parse_url($referer, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            $host = parse_url('https://'.ltrim($referer, '/'), PHP_URL_HOST);
        }

        if (! is_string($host) || $host === '') {
            return ['subdomain' => null, 'zone' => null];
        }

        $parts = array_values(array_filter(explode('.', Str::lower($host))));
        if (count($parts) < 2) {
            return ['subdomain' => null, 'zone' => null];
        }

        $subdomain = $parts[0] ?? null;
        $zone = end($parts) ?: null;

        if (! is_string($subdomain) || ! preg_match('/^[a-z0-9-]+$/', $subdomain)) {
            $subdomain = null;
        }

        if (! is_string($zone) || ! preg_match('/^[a-z]{2,10}$/', $zone)) {
            $zone = null;
        }

        return [
            'subdomain' => $subdomain,
            'zone' => $zone,
        ];
    }

    private function validateAmoSubdomainAllowedForUser(
        User $user,
        string $subdomain,
        ?string $widget = null,
    ): ?string
    {
        $subdomain = Str::lower(trim($subdomain));

        if ($subdomain === '') {
            return null;
        }

        $subdomainBelongsToAnotherUser = Account::query()
            ->where('user_id', '<>', $user->id)
            ->whereNotNull('subdomain')
            ->where('subdomain', '<>', '')
            ->whereRaw('LOWER(subdomain) = ?', [$subdomain])
            ->exists();

        if ($subdomainBelongsToAnotherUser) {
            return 'Этот amoCRM домен уже подключен к другому аккаунту платформы.';
        }

        if (Account::allowsDifferentAmoDomain($widget, $subdomain)) {
            return null;
        }

        $connectedUserSubdomains = Account::query()
            ->where('user_id', $user->id)
            ->whereNotNull('subdomain')
            ->where('subdomain', '<>', '')
            ->where(function ($query): void {
                $query->where('active', true)
                    ->orWhere(function ($query): void {
                        $query->whereNotNull('access_token')
                            ->where('access_token', '<>', '');
                    })
                    ->orWhere(function ($query): void {
                        $query->whereNotNull('refresh_token')
                            ->where('refresh_token', '<>', '');
                    });
            })
            ->get(['widget', 'subdomain'])
            ->reject(static fn (Account $account): bool =>
                Account::allowsDifferentAmoDomain($account->widget, $account->subdomain)
            )
            ->pluck('subdomain')
            ->map(static fn (mixed $value): string => Str::lower(trim((string) $value)))
            ->filter()
            ->unique()
            ->values();

        $differentSubdomain = $connectedUserSubdomains
            ->first(static fn (string $connectedSubdomain): bool => $connectedSubdomain !== $subdomain);

        if ($differentSubdomain !== null) {
            return $this->amoDomainMismatchMessage($differentSubdomain, $subdomain);
        }

        return null;
    }

    private function amoDomainMismatchMessage(?string $currentSubdomain, ?string $incomingSubdomain): string
    {
        $currentSubdomain = $currentSubdomain ? Str::lower(trim($currentSubdomain)) : 'другой домен';
        $incomingSubdomain = $incomingSubdomain ? Str::lower(trim($incomingSubdomain)) : 'новый домен';

        return sprintf(
            'У аккаунта уже подключен amoCRM домен %s. Подключение %s запрещено: все виджеты должны работать только с одним amoCRM доменом.',
            $currentSubdomain,
            $incomingSubdomain,
        );
    }

    private function flattenPayload(array $payload, string $prefix = ''): array
    {
        $flat = [];

        foreach ($payload as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $flat += $this->flattenPayload($value, $path);

                continue;
            }

            $flat[$path] = $value;
            $flat[(string) $key] = $value;
        }

        return $flat;
    }

    private function firstFilledValue(array $flat, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $flat)) {
                continue;
            }

            $value = $flat[$key];

            if (is_string($value)) {
                $value = trim($value);
            }

            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function normalizeSubdomain(string $value): ?string
    {
        $value = Str::lower(trim($value));

        if ($value === '') {
            return null;
        }

        $value = preg_replace('/^https?:\/\//', '', $value);
        $value = preg_replace('/\.amocrm\..*$/', '', (string) $value);
        $value = explode('/', (string) $value)[0] ?? '';
        $value = explode(':', (string) $value)[0] ?? '';

        if (! preg_match('/^[a-z0-9-]+$/', (string) $value)) {
            return null;
        }

        return (string) $value;
    }
}
// TODO пуши в телегу
