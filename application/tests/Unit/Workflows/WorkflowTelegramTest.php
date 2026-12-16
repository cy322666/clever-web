<?php

namespace Tests\Unit\Workflows;

use App\Workflows\Actions\TelegramSendMessageAction;
use App\Workflows\Context\WorkflowContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\WorkflowCanvasDatabase;
use Tests\Support\WorkflowCanvasFixture;
use Tests\TestCase;

class WorkflowTelegramTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowCanvasDatabase::prepare();
        Http::preventStrayRequests();
    }

    public function test_a_send_is_encrypted_in_config_and_simulated_by_default(): void
    {
        $config = TelegramSendMessageAction::protectConfig(['bot_token' => '12345:test-token', 'chat_id' => '-1001', 'text' => 'Привет, {{ $json.name }}']);
        $this->assertArrayNotHasKey('bot_token', $config);
        $this->assertStringNotContainsString('test-token', json_encode($config));
        $this->assertSame('12345:test-token', Crypt::decryptString($config['bot_token_encrypted']));
        $context = (new WorkflowContext)->setTriggerData(['name' => 'Анна'])->setVariable('_dry_run', true);
        $result = (new TelegramSendMessageAction)->handle($config, $context);
        $this->assertSame('Привет, Анна', $result['output']['text']);
        $this->assertTrue($result['output']['dry_run']);
        $this->assertArrayNotHasKey('reply_markup', $result['output']);
        Http::assertNothingSent();
    }

    public function test_real_mode_uses_send_message_and_never_exposes_the_token_in_errors(): void
    {
        Http::fake(['api.telegram.org/*' => Http::sequence()->push(['ok' => true, 'result' => ['message_id' => 7]])->push(['ok' => false, 'description' => 'token 12345:test-token'], 400)]);
        $config = TelegramSendMessageAction::protectConfig(['bot_token' => '12345:test-token', 'chat_id' => '-1001', 'text' => 'Тест', 'parse_mode' => 'HTML']);
        $result = (new TelegramSendMessageAction)->handle($config, new WorkflowContext);
        $this->assertSame(7, $result['output']['message_id']);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/sendMessage') && $r['text'] === 'Тест' && $r['parse_mode'] === 'HTML');
        $result = (new TelegramSendMessageAction)->handle($config, new WorkflowContext);
        $this->assertFalse($result['success']);
        $this->assertStringNotContainsString('test-token', $result['error']);
    }

    public function test_forbidden_response_explains_the_actual_bot_permission_problem(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response([
            'ok' => false,
            'description' => 'Forbidden: bot was blocked by the user',
        ], 403)]);
        $config = TelegramSendMessageAction::protectConfig([
            'bot_token' => '12345:test-token',
            'chat_id' => '123',
            'text' => 'Тест',
        ]);

        $result = (new TelegramSendMessageAction)->handle($config, new WorkflowContext);

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Telegram отклонил сообщение (код 403): Пользователь заблокировал бота. Разблокируйте его и нажмите Start.',
            $result['error'],
        );
    }

    public function test_sends_only_url_buttons_in_order_and_resolves_expressions(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
        $config = TelegramSendMessageAction::protectConfig([
            'bot_token' => '12345:test-token',
            'chat_id' => '123',
            'text' => 'Новая заявка',
            'inline_buttons' => [
                'first-row' => ['text' => 'Открыть {{ $json.name }}', 'url' => '{{ $json.link }}', 'callback_data' => 'ignored'],
                'second-row' => ['text' => 'Написать', 'url' => 'tg://user?id=123'],
            ],
        ]);
        $context = (new WorkflowContext)->setTriggerData(['name' => 'заявку', 'link' => 'https://example.test/order/42']);

        $result = (new TelegramSendMessageAction)->handle($config, $context);

        $this->assertTrue($result['success']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['reply_markup'] === ['inline_keyboard' => [
                [['text' => 'Открыть заявку', 'url' => 'https://example.test/order/42']],
                [['text' => 'Написать', 'url' => 'tg://user?id=123']],
            ]]);
    }

    public function test_invalid_resolved_button_url_stops_before_sending(): void
    {
        $config = TelegramSendMessageAction::protectConfig([
            'bot_token' => '12345:test-token',
            'chat_id' => '123',
            'text' => 'Новая заявка',
            'inline_buttons' => [['text' => 'Открыть', 'url' => '{{ $json.link }}']],
        ]);
        $context = (new WorkflowContext)->setTriggerData(['link' => 'javascript:alert(1)']);

        $result = (new TelegramSendMessageAction)->handle($config, $context);

        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $this->assertStringContainsString('для кнопки Telegram №1', $result['error']);
        Http::assertNothingSent();
    }

    public function test_saving_the_form_preserves_a_hidden_token_when_only_text_changes(): void
    {
        $page = Livewire::test(WorkflowCanvasFixture::class, ['workflowActions' => [['id' => 'telegram', 'type' => 'telegram_send_message', 'config' => TelegramSendMessageAction::protectConfig(['bot_token' => '12345:test-token', 'chat_id' => '-1001', 'text' => 'Первое'])]]])->call('openWorkflowActionEditor', 'telegram');
        $before = $page->get('workflowActions')[0]['config']['bot_token_encrypted'];
        $page->set('mountedActions.0.data.text', 'Другое')->call('callMountedAction')->assertHasNoErrors();
        $this->assertSame($before, $page->get('workflowActions')[0]['config']['bot_token_encrypted']);
        $this->assertArrayNotHasKey('bot_token', $page->get('workflowActions')[0]['config']);
    }

    public function test_editor_saves_continue_on_error_only_when_enabled(): void
    {
        $page = Livewire::test(WorkflowCanvasFixture::class, ['workflowActions' => [[
            'id' => 'telegram',
            'type' => 'telegram_send_message',
            'config' => TelegramSendMessageAction::protectConfig([
                'bot_token' => '12345:test-token',
                'chat_id' => '-1001',
                'text' => 'Тест',
            ]),
        ]]]);
        $step = $page->get('workflowActions')[0];
        $this->assertFalse(TelegramSendMessageAction::continuesAfterError($step));

        $page->call('openWorkflowActionEditor', 'telegram')
            ->set('mountedActions.0.data.continue_on_error', true)
            ->call('callMountedAction')->assertHasNoErrors();

        $this->assertTrue(TelegramSendMessageAction::continuesAfterError($page->get('workflowActions')[0]));
    }
}
