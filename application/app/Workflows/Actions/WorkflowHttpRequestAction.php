<?php

namespace App\Workflows\Actions;

use App\Support\ErrorMessage;
use App\Forms\Components\WorkflowValueInput;
use App\Forms\Components\WorkflowHeadersInput;
use App\Services\Workflows\WorkflowHttpBody;
use App\Services\Workflows\WorkflowHttpHeaders;
use App\Services\Workflows\WorkflowHttpStatusCodes;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Http;
use Leek\FilamentWorkflows\Concerns\WorkflowAction;
use Leek\FilamentWorkflows\Context\WorkflowContext;
use RuntimeException;

class WorkflowHttpRequestAction
{
    use WorkflowAction { executeInWorkflow as private executeLegacy; }

    public static function workflowType(): string { return 'http_request'; }
    public static function workflowName(): string { return 'HTTP-запрос'; }
    public static function workflowDescription(): string { return 'Запрос к внешнему API'; }
    public static function workflowIcon(): string { return 'heroicon-o-globe-alt'; }
    public static function workflowCategory(): string { return 'Управление потоком'; }
    public static function workflowDefaultConfig(): array { return ['method'=>'GET', 'timeout'=>15, 'headers'=>'{}', 'body_format'=>'json', 'body'=>'', 'form_fields'=>[], 'multipart_fields'=>[], 'allowed_status_codes'=>'']; }
    public static function workflowConfigSchema(?string $modelClass = null): array
    {
        return [
            WorkflowValueInput::make('method')->label('Метод')->options(array_combine(['GET','POST','PUT','PATCH','DELETE','HEAD'], ['GET','POST','PUT','PATCH','DELETE','HEAD']))->default('GET')->required(),
            WorkflowValueInput::make('url')->label('URL')->placeholder('https://api.example.com/…')->required(),
            WorkflowHeadersInput::make('headers')->label('Заголовки')->default('{}'),
            Select::make('body_format')->label('Формат тела')->options(WorkflowHttpBody::FORMATS)
                ->default('json')->afterStateHydrated(function (Select $component, mixed $state): void {
                    if ($state === null) $component->state('json');
                })->required()->live(),
            WorkflowValueInput::make('body')->label('Тело · JSON')->multiline(6)
                ->visible(fn (Get $get): bool => ($get('body_format') ?? 'json') === 'json')->dehydratedWhenHidden(),
            Repeater::make('form_fields')->label('Параметры формы')->schema([
                WorkflowValueInput::make('name')->label('Параметр')->required(fn (Get $get): bool => $get('../../body_format') === 'form'),
                WorkflowValueInput::make('value')->label('Значение'),
            ])->columns(2)->defaultItems(0)->addActionLabel('Добавить параметр')->reorderable(false)
                ->visible(fn (Get $get): bool => $get('body_format') === 'form')->dehydratedWhenHidden(),
            Repeater::make('multipart_fields')->label('Поля и файлы')->schema([
                WorkflowValueInput::make('name')->label('Имя поля')->placeholder('file')
                    ->required(fn (Get $get): bool => $get('../../body_format') === 'multipart'),
                Select::make('type')->label('Тип')->options(['text' => 'Текст', 'file' => 'Файл из текста'])
                    ->default('text')->live()->required(fn (Get $get): bool => $get('../../body_format') === 'multipart'),
                WorkflowValueInput::make('filename')->label('Имя файла')->placeholder('conversion.csv')
                    ->visible(fn (Get $get): bool => $get('type') === 'file')->dehydratedWhenHidden()
                    ->required(fn (Get $get): bool => $get('../../body_format') === 'multipart' && $get('type') === 'file'),
                WorkflowValueInput::make('content_type')->label('MIME-тип')->placeholder('text/csv')->default('text/plain')
                    ->visible(fn (Get $get): bool => $get('type') === 'file')->dehydratedWhenHidden()
                    ->required(fn (Get $get): bool => $get('../../body_format') === 'multipart' && $get('type') === 'file'),
                WorkflowValueInput::make('value')->label('Значение')->multiline(4)->columnSpanFull(),
            ])->columns(2)->defaultItems(0)->addActionLabel('Добавить поле')
                ->extraAttributes(['class' => 'workflow-http-multipart'])
                ->visible(fn (Get $get): bool => $get('body_format') === 'multipart')->dehydratedWhenHidden(),
            WorkflowValueInput::make('timeout')->label('Таймаут, секунд')->default(15),
            TextInput::make('allowed_status_codes')->label('Допустимые коды ответа')->placeholder('404, 409')
                ->maxLength(255)
                ->helperText('Ответы 2xx проходят всегда. Укажите дополнительные коды через запятую, чтобы передать ответ дальше, например в условие. Пусто: остальные коды остановят запуск.')
                ->rules([fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                    try { WorkflowHttpStatusCodes::parse($value); }
                    catch (RuntimeException $error) { $fail(ErrorMessage::forDisplay($error->getMessage())); }
                }]),
        ];
    }

    protected function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) return [$host];
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        return array_values(array_unique(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records ?: []))));
    }

    public function executeInWorkflow(array $config, WorkflowContext $context): array
    {
        // The engine has already interpolated these fields. Data containing {{ ... }} is literal.
        if (($config['body_format'] ?? null) === 'multipart') {
            return $this->send($config, $context, resolved: true);
        }

        return $this->executeLegacy($config, $context);
    }

    public function handle(array $config, ?WorkflowContext $context = null): array
    {
        return $this->send($config, $context, resolved: false);
    }

    private function send(array $config, ?WorkflowContext $context, bool $resolved): array
    {
        try {
            $allowedStatusCodes = WorkflowHttpStatusCodes::parse($config['allowed_status_codes'] ?? null);
            if ($context && !$resolved) $config = $context->resolve($config);
            $url = (string)($config['url'] ?? '');
            $parts = parse_url($url);
            $host = strtolower(trim($parts['host'] ?? '', '[]'));
            if (!$host || !in_array($parts['scheme'] ?? '', ['http','https'], true) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\\\\]/', $url)) {
                throw new RuntimeException('Укажите публичный HTTP(S) URL без логина и пароля в адресе.');
            }
            $blocked = array_map('strtolower', config('filament-workflows.http_request.blocked_domains', []));
            $allowed = array_map('strtolower', config('filament-workflows.http_request.allowed_domains', []));
            if (in_array($host, $blocked, true) || ($allowed !== [] && !in_array($host, $allowed, true))) throw new RuntimeException('Этот домен запрещён настройками HTTP-запросов.');
            $method = strtoupper((string)($config['method'] ?? 'GET'));
            if (!in_array($method, ['GET','POST','PUT','PATCH','DELETE','HEAD'], true)) throw new RuntimeException('Недопустимый HTTP-метод.');
            $timeout = filter_var($config['timeout'] ?? 15, FILTER_VALIDATE_INT);
            if (!$timeout || $timeout < 1 || $timeout > 30) throw new RuntimeException('Таймаут: от 1 до 30 секунд.');
            $headers = WorkflowHttpHeaders::parse($config['headers'] ?? []);
            $format = WorkflowHttpBody::format($config);
            if ($format === 'form') {
                $body = WorkflowHttpBody::form($config['form_fields'] ?? []);
            } elseif ($format === 'multipart') {
                $body = WorkflowHttpBody::multipart($config['multipart_fields'] ?? []);
            } else {
                $body = $config['body'] ?? '';
                if (is_string($body) && $body !== '') $body = trim($body) === '{}' ? (object)[] : json_decode($body, true, 64, JSON_THROW_ON_ERROR);
                if (strlen(json_encode($body)) > WorkflowHttpBody::MAX_BYTES) throw new RuntimeException('Тело запроса превышает 1 МБ.');
            }
            if ($context?->getTriggerSource() === 'test' || $context?->getVariable('_dry_run') || $context?->getVariable('_test_mode')) {
                return ['success'=>true, 'output'=>['dry_run'=>true, 'method'=>$method, 'message'=>'HTTP-запрос не отправлен в тестовом режиме.']];
            }
            $ips = $this->addresses($host);
            if (!$ips) throw new RuntimeException('Не удалось определить публичный адрес сервера.');
            foreach ($ips as $ip) {
                $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
                if (!$public || \Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, ['100.64.0.0/10','198.18.0.0/15']) || (str_contains($ip, ':') ? !preg_match('/^[23][0-9a-f]{3}:/i', $ip) : (int)explode('.', $ip)[0] >= 224)) throw new RuntimeException('Запросы во внутреннюю сеть запрещены.');
            }
            $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
            // Pin the validated address: no second DNS lookup, redirects or environment proxy.
            $address = str_contains($ips[0], ':') ? '['.$ips[0].']' : $ips[0];
            $options = ['allow_redirects'=>false, 'proxy'=>'', 'verify'=>true, 'stream'=>true,
                'curl'=>[CURLOPT_RESOLVE=>[$host.':'.$port.':'.$address]],
            ];
            $hasBody = !in_array($method, ['GET','HEAD'], true);
            if ($hasBody && $format !== 'json') {
                // The selected format owns Content-Type, including saved mixed-case JSON headers.
                $headers = array_filter($headers, fn ($key) => strtolower($key) !== 'content-type', ARRAY_FILTER_USE_KEY);
            }
            $request = Http::withHeaders($headers)->withHeaders(['Accept-Encoding'=>'identity'])->connectTimeout(5)->timeout($timeout);
            if ($hasBody && $format === 'form') $request->withBody($body, 'application/x-www-form-urlencoded');
            elseif ($hasBody && $format === 'multipart') $options['body'] = $body;
            elseif ($hasBody && $body !== '') $options['json'] = $body;
            $response = $request->send($method, $url, $options);
            $stream = $response->toPsrResponse()->getBody();
            try {
                $raw = '';
                while (!$stream->eof() && strlen($raw) <= 1048576) $raw .= $stream->read(min(8192, 1048577 - strlen($raw)));
                if (strlen($raw) > 1048576) throw new RuntimeException('Ответ HTTP превышает 1 МБ.');
            } finally { $stream->close(); }
            $decoded = json_decode($raw, true);
            $output = ['status'=>$response->status(), 'body'=>json_last_error() === JSON_ERROR_NONE ? $decoded : $raw, 'success'=>$response->successful()];
            $accepted = $response->successful() || in_array($response->status(), $allowedStatusCodes, true);
            return $accepted ? ['success'=>true,'output'=>$output] : ['success'=>false,'error'=>'HTTP '.$response->status(),'output'=>$output];
        } catch (\JsonException) {
            return ['success'=>false,'error'=>'Некорректный JSON в заголовках или теле запроса.'];
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return ['success'=>false,'error'=>'Сервер недоступен или истёк таймаут HTTP-запроса.'];
        } catch (\Throwable $e) {
            return ['success'=>false,'error'=>$e instanceof RuntimeException ? $e->getMessage() : 'Не удалось выполнить HTTP-запрос.'];
        }
    }
}
