<?php

namespace App\Filament\Resources\Integrations\Adesk\Pages;

use App\Filament\Resources\Integrations\Adesk\AdeskResource;
use App\Models\amoCRM\Field;
use App\Models\amoCRM\Status;
use App\Services\Payments\Adesk\AdeskException;
use App\Services\Payments\Adesk\Api;
use App\Services\Payments\Adesk\Installation;
use App\Services\Payments\Ledger;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

class EditAdesk extends EditRecord
{
    protected static string $resource = AdeskResource::class;

    protected static ?string $title = 'Adesk';

    private const METRICS = ['paid' => 'Оплачено', 'balance' => 'Остаток', 'overdue' => 'Просрочено', 'percent' => 'Процент оплаты'];

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();
        abort_unless(AdeskResource::canViewAny() && $this->getRecord()->user_id === auth()->id(), 403);
    }

    protected function getHeaderActions(): array
    {
        $setting = $this->getRecord();

        return [
            Action::make('archive')->label('Скачать виджет')->color('gray')->action(function () {
                $this->authorizeAccess();

                return response()->download(resource_path('amocrm/adesk/widget.zip'), 'widget.zip');
            }),
            Action::make('account')->label($setting->connected() ? $setting->account->subdomain.'.amocrm.ru' : 'Подключить amoCRM')
                ->color('gray')->disabled(! Installation::configured())
                ->tooltip(Installation::configured() ? null : 'Для подключения нужны ключи интеграции Adesk в amoCRM.')
                ->url(fn () => Installation::url($setting)),
            Action::make('token')->label($setting->api_token ? 'Подключение Adesk' : 'Подключить Adesk')
                ->modalHeading('Подключение Adesk')->modalSubmitActionLabel('Проверить и сохранить')
                ->schema([TextInput::make('token')->label('API-токен')->password()->autocomplete('off')->maxLength(2048)
                    ->required(! $setting->api_token)->helperText($setting->api_token
                        ? 'Оставьте пустым, чтобы обновить счета и статьи.' : 'Скопируйте ключ в профиле Adesk.')])
                ->action(function (array $data) use ($setting) {
                    $this->authorizeAccess();
                    $token = trim((string) ($data['token'] ?? '')) ?: $setting->api_token;
                    try {
                        $catalog = (new Api($token))->catalog();
                        if (! $catalog['banks'] || ! $catalog['categories']) {
                            throw new AdeskException('Нужны открытый рублёвый счёт и статья доходов.', false);
                        }
                        if ($setting->deals()->exists() && ! isset($catalog['banks'][$setting->settings['bank_id']])) {
                            throw new AdeskException('Этот ключ не даёт доступа к счёту действующих платежей.', false);
                        }
                    } catch (AdeskException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }
                    $setting->forceFill(['api_token' => $token, 'catalog' => $catalog])->save();
                    Notification::make()->title('Счета и статьи Adesk загружены')->success()->send();
                }),
            Action::make('history')->label('Журнал')->color('gray')->url(AdeskResource::getUrl('history', ['record' => $setting])),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $setting = $this->getRecord();
        $inn = [];
        $numeric = [];
        $text = [];
        $entities = ['companies' => 'Компания', 'contacts' => 'Контакт', 'leads' => 'Сделка'];
        foreach (Field::getAllFields()->whereIn('entity_type', array_keys($entities))->whereIn('type', ['text', 'numeric', 'textarea', 'monetary'])
            ->orderBy('name')->get() as $field) {
            $id = $field->field_id;
            $inn[$field->entity_type.':'.$id] = $entities[$field->entity_type].' · '.$field->name;
            if ($field->entity_type === 'leads') {
                $numeric[$id] = $field->name;
                if (in_array($field->type, ['text', 'textarea'], true)) {
                    $text[$id] = $field->name;
                }
            }
        }
        $stages = Status::getTriggerStatuses();
        $components = [
            Section::make('Платежи по сделкам')->columns(2)->schema([
                Toggle::make('enabled')->label('Синхронизация включена')->columnSpanFull(),
                Select::make('settings.bank_id')->label('Расчётный счёт')->searchable()
                    ->options(fn () => $setting->catalog['banks'] ?? [])->required(),
                Select::make('settings.category_id')->label('Статья доходов')->searchable()
                    ->options(fn () => $setting->catalog['categories'] ?? [])->required(),
                Select::make('settings.inn')->label('Поле ИНН')->options($inn)->searchable()->required(),
                Select::make('settings.pipelines')->label('Воронки')->multiple()->options(Status::getTriggerPipelines())->required(),
                TextEntry::make('hook')->label('Адрес вебхука Adesk')->copyable()->columnSpanFull()
                    ->visible($setting->connected())->state(fn () => route('adesk.hook', [$setting->id, $setting->signature()]))
                    ->helperText('В Adesk выберите создание, изменение, подтверждение и удаление операций.'),
            ])->columnSpanFull(),
            Section::make('Поля сделки')->description('Куда записывать суммы в рублях и процент оплаты.')->columns(2)
                ->schema(collect(self::METRICS)->map(fn ($label, $key) => Select::make('settings.fields.'.$key)
                    ->label($label)->options($numeric)->searchable())->values()->all())->columnSpanFull(),
        ];
        foreach (Ledger::TRIGGERS as $key => $title) {
            $base = 'settings.actions.'.$key.'.';
            $components[] = Section::make($title)->columns(2)->collapsible()->schema([
                Select::make($base.'stage')->label('Перевести на этап')->options($stages)->searchable()->columnSpanFull(),
                TextInput::make($base.'task')->label('Задача ответственному за сделку')->maxLength(500),
                TextInput::make($base.'minutes')->label('Срок задачи, минут')->integer()->minValue(1)->maxValue(525600)->default(60),
                Select::make($base.'field')->label('Текстовое поле сделки')->options($text)->searchable()->live(),
                TextInput::make($base.'value')->label('Установить значение')->maxLength(255)
                    ->required(fn (Get $get) => filled($get($base.'field'))),
            ])->columnSpanFull();
        }

        return $schema->components($components);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return ['enabled' => $this->getRecord()->enabled, 'settings' => $data['settings'] ?? []];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $setting = $this->getRecord();
        $options = $data['settings'];
        if ($data['enabled'] && (! $setting->connected() || ! $setting->api_token)) {
            throw ValidationException::withMessages(['data.enabled' => 'Подключите amoCRM и Adesk.']);
        }
        if ($setting->deals()->exists() && (int) $options['bank_id'] !== (int) $setting->settings['bank_id']) {
            throw ValidationException::withMessages(['data.settings.bank_id' => 'Счёт действующих графиков нельзя сменить.']);
        }
        $metrics = array_filter($options['fields'] ?? []);
        if (count($metrics) !== count(array_unique($metrics))) {
            throw ValidationException::withMessages(['data.settings.fields.paid' => 'Выберите разные поля для финансовых показателей.']);
        }
        foreach ($options['actions'] ?? [] as $key => $rule) {
            if (filled($rule['field'] ?? null) && in_array($rule['field'], $metrics)) {
                throw ValidationException::withMessages(["data.settings.actions.$key.field" => 'Это поле уже используется для суммы или процента.']);
            }
            if (! empty($rule['stage']) && ! in_array(explode('.', $rule['stage'])[0], $options['pipelines'])) {
                throw ValidationException::withMessages(["data.settings.actions.$key.stage" => 'Добавьте целевую воронку в настройки виджета.']);
            }
        }

        return ['enabled' => $data['enabled'], 'settings' => $options];
    }

    protected function getFormActions(): array
    {
        return [$this->getSaveFormAction()];
    }
}
