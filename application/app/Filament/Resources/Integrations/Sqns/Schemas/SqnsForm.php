<?php

namespace App\Filament\Resources\Integrations\Sqns\Schemas;

use App\Jobs\Sqns\SyncVisits;
use App\Models\amoCRM\Field;
use App\Models\amoCRM\Staff;
use App\Models\amoCRM\Status;
use App\Models\Integrations\Sqns\Setting;
use App\Services\Sqns\BranchBilling;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;

class SqnsForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Group::make([
                    Section::make('Подключение SQNS')
                        ->columns(2)
                        ->schema([
                            TextInput::make('email')
                                ->label('Email')
                                ->email()
                                ->required(),

                            TextInput::make('password')
                                ->label('Пароль')
                                ->password()
                                ->revealable()
                                ->dehydrated(fn (?string $state): bool => filled($state))
                                ->required(fn (?Setting $record): bool => blank($record?->password)),
                        ]),

                    Section::make()
                        ->key('common_settings')
                        ->collapsible()
                        ->columns(2)
                        ->schema(self::routingFields()),

                    self::branchSettings(),

                    Section::make('Настройка полей amoCRM')
                        ->key('field_mapping')
                        ->compact()
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            Tabs::make('Маппинг полей')
                                ->contained(false)
                                ->extraAttributes(['class' => 'sqns-field-tabs'])
                                ->persistTabInQueryString('sqns-fields-tab')
                                ->tabs([
                                    Tab::make('Сделка')
                                        ->icon('heroicon-o-briefcase')
                                        ->schema([
                                            Repeater::make('fields_lead')
                                                ->hiddenLabel()
                                                ->schema(self::mappingFields(
                                                    fn ($record = null): array => self::fieldOptions($record, 'leads'),
                                                ))
                                                ->columns(2)
                                                ->defaultItems(0)
                                                ->reorderable(false)
                                                ->addActionLabel('+ Добавить поле сделки'),
                                        ]),

                                    Tab::make('Контакт')
                                        ->icon('heroicon-o-user')
                                        ->schema([
                                            Repeater::make('fields_contact')
                                                ->hiddenLabel()
                                                ->schema(self::mappingFields(
                                                    fn ($record = null): array => self::fieldOptions($record, 'contacts'),
                                                ))
                                                ->columns(2)
                                                ->defaultItems(0)
                                                ->reorderable(false)
                                                ->addActionLabel('+ Добавить поле контакта'),
                                        ]),
                                ]),
                        ]),
                ])->columnSpan(2),

                Section::make()
                    ->compact()
                    ->extraAttributes(['class' => 'self-start h-fit'])
                    ->schema([
                        Actions::make([
                            Action::make('instruction')
                                ->label('Инструкция')
                                ->icon('heroicon-o-book-open')
                                ->color('gray')
                                ->disabled()
                                ->modalHeading('Как настроить SQNS')
                                ->modalContent(fn () => view('filament.integrations.sqns.instructions'))
                                ->modalSubmitAction(false)
                                ->modalCancelActionLabel('Закрыть'),
                        ])->key('guide')->fullWidth(),

                        Actions::make([self::syncVisitsAction()])->key('visits')->fullWidth(),

                        Actions::make([
                            Action::make('pricing')
                                ->label('Тарифы')
                                ->icon('heroicon-o-tag')
                                ->color('gray')
                                ->modalHeading('Тарифы SQNS')
                                ->modalDescription('Цена за один филиал.')
                                ->modalWidth(Width::Large)
                                ->extraModalWindowAttributes(['class' => 'sqns-pricing-modal'])
                                ->modalContent(fn () => view('filament.integrations.sqns.pricing', ['prices' => Setting::$cost, 'periods' => BranchBilling::PERIODS]))
                                ->modalSubmitAction(false)
                                ->modalCancelAction(false),
                        ])->key('tariffs')->fullWidth(),

                        Actions::make([self::invoiceAction()])->key('sqns_invoice')->fullWidth(),
                    ]),
            ])
            ->columns(3);
    }

    private static function invoiceAction(): Action
    {
        return Action::make('request_invoice')
            ->label('Запросить счёт')
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->modalHeading('Счёт за филиалы SQNS')
            ->modalSubmitActionLabel('Запросить счёт')
            ->schema([
                TextInput::make('quantity')
                    ->label('Количество филиалов')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(BranchBilling::MAX_BRANCHES)
                    ->default(fn (Setting $record): int => max(
                        count($record->branchOrganizationIds()),
                        app(BranchBilling::class)->appFor($record)?->sqnsPaidBranches() ?? 1,
                    ))
                    ->live(onBlur: true)
                    ->required(),
                Select::make('period_months')
                    ->label('Срок')
                    ->options(BranchBilling::PERIODS)
                    ->default(3)
                    ->live()
                    ->required(),
                TextEntry::make('invoice_total')
                    ->label('К оплате')
                    ->state(function (Get $get): ?string {
                        $quantity = filter_var($get('quantity'), FILTER_VALIDATE_INT);
                        $months = (int) $get('period_months');

                        if ($quantity < 1 || $quantity > BranchBilling::MAX_BRANCHES || ! isset(BranchBilling::PERIODS[$months])) {
                            return null;
                        }

                        return number_format(BranchBilling::amount($quantity, $months), 0, '.', ' ').' руб';
                    }),
            ])
            ->action(function (Setting $record, array $data): void {
                app(BranchBilling::class)->requestInvoice($record, (int) $data['quantity'], (int) $data['period_months']);
                Notification::make()->title('Заявка на счёт принята')->success()->send();
            });
    }

    private static function syncVisitsAction(): Action
    {
        return Action::make('sync_visits')
            ->label('Загрузить визиты')
            ->icon('heroicon-o-arrow-path')
            ->disabled(fn (?Setting $record): bool => ! $record?->isReadyToSync())
            ->tooltip(fn (?Setting $record): ?string => $record?->isReadyToSync()
                ? null
                : 'Сначала подключите SQNS и настройте все этапы amoCRM.')
            ->schema([
                DatePicker::make('date_from')
                    ->label('С')
                    ->default(now()->subDays(30)->toDateString())
                    ->required(),
                DatePicker::make('date_till')
                    ->label('По')
                    ->default(now()->addMonths(6)->toDateString())
                    ->afterOrEqual('date_from')
                    ->required(),
            ])
            ->action(function (Setting $record, array $data): void {
                SyncVisits::dispatch($record->id, (string) $data['date_from'], (string) $data['date_till']);

                Notification::make()
                    ->title('Загрузка визитов поставлена в очередь')
                    ->success()
                    ->send();
            });
    }

    private static function branchSettings(): Repeater
    {
        return Repeater::make('branch_settings')
            ->label('Филиалы')
            ->hiddenLabel()
            ->schema([
                Select::make('organization_id')
                    ->label('Филиал')
                    ->options(fn (?Setting $record): array => self::organizationOptions($record))
                    ->searchable()
                    ->live()
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                    ->distinct()
                    ->required()
                    ->columnSpanFull(),

                ...self::routingFields(branch: true),
            ])
            ->columns(2)
            ->defaultItems(0)
            ->reorderable(false)
            ->collapsed()
            ->addActionLabel('+ Добавить филиал')
            ->itemLabel(fn (array $state, ?Setting $record): ?string => self::organizationOptions($record)[$state['organization_id'] ?? ''] ?? 'Новый филиал')
            ->columnSpanFull();
    }

    private static function routingFields(bool $branch = false): array
    {
        $pipelines = Select::make('pipelines')
            ->label('Воронки SQNS')
            ->options(fn (?Setting $record): array => self::pipelineOptions($record))
            ->multiple()
            ->searchable()
            ->live()
            ->afterStateUpdated(function (Get $get, Set $set) use ($branch): void {
                $allowed = self::routingPipelineIds($get, $branch);

                if ($allowed === []) {
                    return;
                }

                foreach (array_keys(Setting::STATUS_MAPPING_FIELDS) as $field) {
                    $mapping = $get($field);
                    if (filled($mapping) && ! in_array((int) $mapping, $allowed, true)) {
                        $set($field, null);
                    }
                }
            });

        $responsible = Select::make('default_responsible_user_id')
            ->label('Ответственный по умолчанию')
            ->options(fn (?Setting $record): array => self::staffOptions($record))
            ->searchable();

        if ($branch) {
            $pipelines->placeholder('Как в общих настройках');
            $responsible->placeholder('Как в общих настройках');
        } else {
            $pipelines->helperText('Поиск и создание сделок выполняются только в этих воронках.');
        }

        $fields = [$pipelines, $responsible];

        foreach (Setting::STATUS_MAPPING_FIELDS as $field => $label) {
            $fields[] = Select::make($field)
                ->label($label)
                ->options(fn (Get $get, ?Setting $record): array => self::statusOptions($record, self::routingPipelineIds($get, $branch)))
                ->searchable()
                ->placeholder(fn (Get $get): string => $branch && self::canInheritStatus($get, $field)
                    ? 'Как в общих настройках'
                    : 'Выберите этап')
                ->required(fn (Get $get): bool => ! $branch || ! self::canInheritStatus($get, $field));
        }

        return $fields;
    }

    private static function routingPipelineIds(Get $get, bool $branch): array
    {
        $pipelines = $get('pipelines') ?: ($branch ? $get('../../pipelines') : []);

        return array_map('intval', (array) $pipelines);
    }

    private static function canInheritStatus(Get $get, string $field): bool
    {
        $pipelines = array_map('intval', (array) $get('pipelines'));

        return $pipelines === [] || in_array((int) $get('../../'.$field), $pipelines, true);
    }

    private static function organizationOptions(?Setting $record): array
    {
        return $record?->exists ? $record->organizationOptions() : [];
    }

    private static function mappingFields(callable $amoFields): array
    {
        return [
            Select::make('field_sqns')
                ->label('SQNS')
                ->searchable()
                ->options(Setting::sourceFieldOptions()),

            Select::make('field_amo')
                ->label('amoCRM')
                ->searchable()
                ->options($amoFields),
        ];
    }

    private static function ownerUserId(mixed $record): ?int
    {
        return $record instanceof Setting && $record->user_id
            ? (int) $record->user_id
            : (auth()->id() ? (int) auth()->id() : null);
    }

    private static function pipelineOptions(mixed $record): array
    {
        $userId = self::ownerUserId($record);

        return $userId ? Status::query()
            ->where('user_id', $userId)
            ->where('active', true)
            ->where('is_archive', false)
            ->select('pipeline_id', 'pipeline_name')
            ->groupBy('pipeline_id', 'pipeline_name')
            ->orderBy('pipeline_name')
            ->pluck('pipeline_name', 'pipeline_id')
            ->toArray() : [];
    }

    private static function statusOptions(mixed $record, array $pipelineIds): array
    {
        $userId = self::ownerUserId($record);
        $options = [];

        if (! $userId) {
            return $options;
        }

        foreach (Status::query()
            ->where('user_id', $userId)
            ->where('active', true)
            ->where('is_archive', false)
            ->when($pipelineIds !== [], fn ($query) => $query->whereIn('pipeline_id', $pipelineIds))
            ->where('name', '!=', 'Неразобранное')
            ->orderBy('pipeline_name')
            ->orderBy('id')
            ->get() as $status) {
            $options[$status->pipeline_name][$status->pipeline_id.'.'.$status->status_id] = $status->name;
        }

        return $options;
    }

    private static function staffOptions(mixed $record): array
    {
        $userId = self::ownerUserId($record);

        return $userId ? Staff::query()
            ->where('user_id', $userId)
            ->where('active', true)
            ->orderBy('name')
            ->pluck('name', 'staff_id')
            ->toArray() : [];
    }

    private static function fieldOptions(mixed $record, string $entityType): array
    {
        $userId = self::ownerUserId($record);

        if (! $userId) {
            return [];
        }

        $options = Field::query()
            ->where('user_id', $userId)
            ->where('active', true)
            ->where('entity_type', $entityType)
            ->orderBy('name')
            ->pluck('name', 'field_id')
            ->toArray();

        return $entityType === 'leads' ? ['system:price' => 'Бюджет'] + $options : $options;
    }
}
