<?php

namespace Tests\Feature\Core;

use App\Exceptions\Handler;
use App\Filament\App\Pages\Dashboard;
use App\Support\ErrorMessage;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PanelErrorHandlingTest extends TestCase
{
    public function test_all_panels_use_native_livewire_error_handling(): void
    {
        $panels = Filament::getPanels();

        $this->assertArrayHasKey('app', $panels);

        foreach ($panels as $id => $panel) {
            $this->assertFalse($panel->hasErrorNotifications(), $id);
        }
    }

    public function test_dashboard_does_not_override_native_error_handling(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $this->assertFalse(app(Dashboard::class)->hasErrorNotifications());
    }


    public function test_future_panels_inherit_the_same_error_handling(): void
    {
        $this->assertFalse(Panel::make()->id('test-panel')->hasErrorNotifications());
    }

    public function test_normal_database_notifications_stay_enabled(): void
    {
        $this->assertTrue(Filament::getPanel('app')->hasDatabaseNotifications());
    }

    public function test_expired_livewire_requests_stay_419_without_a_redirect(): void
    {
        $request = Request::create('/livewire-test/update', 'POST', server: [
            'HTTP_X_LIVEWIRE' => '1',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $response = app(Handler::class)->render($request, new TokenMismatchException('CSRF token mismatch.'));

        $this->assertSame(419, $response->getStatusCode());
        $this->assertFalse($response->headers->has('Location'));
        $this->assertSame('Срок действия сессии истёк. Обновите страницу и повторите действие.', $response->getData()->message);
    }

    public function test_russian_validation_keeps_the_api_error_structure(): void
    {
        $request = Request::create('/api/check', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $validator = Validator::make([], ['email' => 'required', 'visit_id' => 'required']);
        $response = app(Handler::class)->render($request, new ValidationException($validator));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Заполните поле «Электронная почта». (ещё 1 ошибка)', $response->getData()->message);
        $this->assertSame(['Заполните поле «Электронная почта».'], $response->getData()->errors->email);
        $this->assertNotEmpty($response->getData()->errors->visit_id);
    }

    public function test_error_pages_preserve_http_headers_and_display_russian_text(): void
    {
        $request = Request::create('/panel/workflows');
        $this->app->instance('request', $request);
        $response = app(Handler::class)->render($request, new HttpException(429, 'Too Many Requests', headers: ['Retry-After' => '15']));

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('15', $response->headers->get('Retry-After'));
        $this->assertStringContainsString('Слишком много запросов.', $response->getContent());
    }

    public function test_integration_errors_translate_the_reason_without_exposing_api_responses(): void
    {
        $this->assertSame('SQNS вернула некорректные данные визита №18.', ErrorMessage::forDisplay('SQNS returned invalid data for visit #18.'));
        $this->assertSame(
            'amoCRM. Сервис временно ограничил частоту запросов. (HTTP 429)',
            ErrorMessage::forDisplay('amoCRM API v4 error: POST /api/v4/leads returned 429: {"detail":"private response"}'),
        );
        $this->assertSame('HTTP-запрос отклонён.', ErrorMessage::forDisplay('HTTP-запрос отклонён.'));
    }
}
