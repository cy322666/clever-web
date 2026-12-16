<?php

namespace App\Workflows\Actions;

use App\Support\ErrorMessage;
use App\Forms\Components\WorkflowValueInput;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use App\Services\Workflows\WorkflowCredentials;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Leek\FilamentWorkflows\Concerns\WorkflowAction;
use Leek\FilamentWorkflows\Context\WorkflowContext;

class TelegramSendMessageAction
{
    use WorkflowAction;

    public static function workflowType(): string
    {
        return 'telegram_send_message';
    }

    public static function workflowName(): string
    {
        return 'Отправить сообщение';
    }

    public static function workflowDescription(): string
    {
        return 'Telegram · сообщение от бота';
    }

    public static function workflowIcon(): string
    {
        return 'service-telegram';
    }

    public static function workflowCategory(): string
    {
        return 'Сервисы';
    }

    public static function workflowConfigSchema(?string $modelClass = null): array
    {
        return [
            Select::make('credential_id')->label('Подключение Telegram')->options(fn () => WorkflowCredentials::options('telegram'))
                ->placeholder('Выберите бота')->native()
                ->helperText('Ваши сохранённые боты. Добавить новое подключение — кнопка +.')
                ->createOptionForm([Group::make(WorkflowCredentials::schema('telegram'))->statePath('credentials')])
                ->createOptionModalHeading('Подключить Telegram')
                ->createOptionUsing(fn (array $data, Schema $schema): int => WorkflowCredentials::saveFromForm(['provider' => 'telegram'] + $data, $schema)),
            WorkflowValueInput::make('chat_id')->label('Чат ID')->placeholder('-100… или @channel')->required(),
            WorkflowValueInput::make('text')->label('Сообщение')->multiline(6)->required()->maxLength(4096),
            Repeater::make('inline_buttons')->label('Инлайн-кнопки')
                ->defaultItems(0)->addActionLabel('Добавить кнопку')
                ->schema([
                    WorkflowValueInput::make('text')->label('Текст кнопки')->required()->rules(['string']),
                    WorkflowValueInput::make('url')->label('Ссылка')->placeholder('https://example.com')->required()
                        ->rules([fn () => static function (string $attribute, mixed $value, \Closure $fail): void {
                            $valid = is_string($value) && (self::validButtonUrl($value)
                                || (str_contains($value, '{{') && str_contains($value, '}}')));
                            if (!$valid) {
                                $fail('Укажите корректную ссылку HTTP, HTTPS или tg://.');
                            }
                        }]),
                ]),
            WorkflowValueInput::make('parse_mode')->label('Формат')->options(['plain' => 'Обычный текст', 'HTML' => 'HTML', 'MarkdownV2' => 'Markdown V2'])->default('plain')
                ->afterStateHydrated(fn (WorkflowValueInput $component, $state) => $component->state($state ?: 'plain')),
            Toggle::make('continue_on_error')->label('Продолжать сценарий при ошибке отправки')->default(false)
                ->helperText('Ошибка останется в истории ноды, но следующие шаги выполнятся. При таймауте доставка сообщения неизвестна.'),
        ];
    }

    public static function continuesAfterError(array $step): bool
    {
        return ($step['type'] ?? null) === self::workflowType()
            && ($step['config']['continue_on_error'] ?? false) === true;
    }

    public static function continuesAfterFailure(array $step, array $result): bool
    {
        if (! self::continuesAfterError($step)) {
            return false;
        }

        if (isset($result['status'])) {
            return $result['status'] === 'error';
        }

        return ($result['success'] ?? true) === false && ($result['retryable'] ?? null) !== false;
    }

    public static function protectConfig(array $config, array $previous = []): array
    {
        if (filled($config['credential_id'] ?? null)) {
            unset($config['bot_token'], $config['bot_token_encrypted']);
            return $config;
        }
        if (filled($config['bot_token'] ?? null)) {
            $config['bot_token_encrypted'] = Crypt::encryptString(trim($config['bot_token']));
        } elseif (isset($previous['bot_token_encrypted'])) {
            $config['bot_token_encrypted'] = $previous['bot_token_encrypted'];
        }
        unset($config['bot_token']);

        return $config;
    }

    public function handle(array $config, ?WorkflowContext $context = null): array
    {
        try {
            $credentialId = $config['credential_id'] ?? null;
            if (filled($credentialId) && (!is_scalar($credentialId) || !preg_match('/^[1-9]\d*$/D', (string) $credentialId))) {
                throw new \RuntimeException('Выберите подключение Telegram из списка.');
            }
            $token = filled($credentialId)
                ? WorkflowCredentials::token((int) $credentialId, $context)
                : (isset($config['bot_token_encrypted']) ? Crypt::decryptString($config['bot_token_encrypted']) : '');
            $config = $context ? $context->resolve($config) : $config;
            $body = ['chat_id' => $config['chat_id'] ?? '', 'text' => $config['text'] ?? ''];
            if (! is_scalar($body['chat_id']) || ! preg_match('/^(?:-?\d+|@[a-zA-Z0-9_]+)$/D', (string) $body['chat_id'])) {
                throw new \RuntimeException('Укажите ID чата или @имя канала.');
            }
            if (! is_string($body['text']) || $body['text'] === '' || mb_strlen($body['text']) > 4096) {
                throw new \RuntimeException('Сообщение должно содержать от 1 до 4096 символов.');
            }
            $format = $config['parse_mode'] ?? 'plain';
            if (! in_array($format, ['plain', '', null, 'HTML', 'MarkdownV2'], true)) {
                throw new \RuntimeException('Неизвестный формат сообщения.');
            }
            if (in_array($format, ['HTML', 'MarkdownV2'], true)) {
                $body['parse_mode'] = $format;
            }
            try {
                $keyboard = self::inlineKeyboard($config['inline_buttons'] ?? []);
            } catch (\InvalidArgumentException $error) {
                return ['success' => false, 'error' => $error->getMessage(), 'retryable' => false];
            }
            if ($keyboard !== []) {
                $body['reply_markup'] = ['inline_keyboard' => $keyboard];
            }
            if ($context?->getVariable('_dry_run') || $context?->getVariable('_test_mode')) {
                return ['success' => true, 'output' => ['dry_run' => true] + $body];
            }
            if (! preg_match('/^\d+:[a-zA-Z0-9_-]+$/D', $token)) {
                throw new \RuntimeException('Добавьте токен Telegram-бота.');
            }
            // Never retry a send automatically: an ambiguous timeout can already have delivered it.
            try {
                $response = Http::withoutRedirecting()->timeout(15)->post('https://api.telegram.org/bot'.$token.'/sendMessage', $body);
            } catch (\Throwable) {
                throw new \RuntimeException('Telegram не подтвердил отправку. Проверьте чат перед повтором.');
            }
            if (! $response->successful() || ! $response->json('ok')) {
                throw new \RuntimeException($this->telegramError($response->status(), $response->json('description'), $token));
            }

            return ['success' => true, 'output' => $response->json('result') ?? []];
        } catch (\Throwable $error) {
            return ['success' => false, 'error' => $error instanceof \Illuminate\Contracts\Encryption\DecryptException ? 'Не удалось прочитать токен. Сохраните его заново.' : $error->getMessage()];
        }
    }

    public static function validButtonUrl(string $url): bool
    {
        return Str::isUrl(trim($url), ['http', 'https', 'tg']);
    }

    private static function inlineKeyboard(mixed $buttons): array
    {
        if (! is_array($buttons)) {
            throw new \InvalidArgumentException('Укажите кнопки Telegram списком.');
        }

        $keyboard = [];
        foreach (array_values($buttons) as $index => $button) {
            $number = $index + 1;
            if (! is_array($button)) {
                throw new \InvalidArgumentException("Проверьте настройки кнопки Telegram №{$number}.");
            }
            $text = $button['text'] ?? null;
            $url = $button['url'] ?? null;
            if (! is_string($text) || trim($text) === '') {
                throw new \InvalidArgumentException("Укажите текст кнопки Telegram №{$number}.");
            }
            if (! is_string($url) || ! self::validButtonUrl($url)) {
                throw new \InvalidArgumentException("Укажите корректную ссылку HTTP, HTTPS или tg:// для кнопки Telegram №{$number}.");
            }

            $keyboard[] = [['text' => trim($text), 'url' => trim($url)]];
        }

        return $keyboard;
    }

    private function telegramError(int $status, mixed $description, string $token): string
    {
        $description = is_string($description) ? trim($description) : '';
        $lower = mb_strtolower($description);
        $reason = match (true) {
            str_contains($lower, 'bot was blocked by the user') => 'Пользователь заблокировал бота. Разблокируйте его и нажмите Start.',
            str_contains($lower, 'bot is not a member') => 'Бот не добавлен в этот чат или канал.',
            str_contains($lower, 'not enough rights'),
            str_contains($lower, 'have no rights'),
            str_contains($lower, 'not enough permissions') => 'У бота нет права отправлять сообщения в этот чат или канал.',
            str_contains($lower, 'chat not found') => 'Чат не найден. Проверьте Chat ID и добавьте бота в чат.',
            str_contains($lower, 'user is deactivated') => 'Получатель Telegram деактивирован.',
            default => $description !== '' ? Str::limit(ErrorMessage::forDisplay($description, $status), 240, '…') : 'Проверьте Chat ID и права бота.',
        };
        $reason = str_replace($token, '[токен скрыт]', $reason);
        $reason = preg_replace('/\b\d+:[a-zA-Z0-9_-]+\b/', '[токен скрыт]', $reason) ?? $reason;

        return 'Telegram отклонил сообщение (код '.$status.'): '.$reason;
    }
}
