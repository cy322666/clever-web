<?php

namespace App\Filament\Resources\Integrations\Sqns\Schemas;

use App\Models\amoCRM\Field;
use App\Models\amoCRM\Staff;
use App\Models\amoCRM\Status;
use App\Models\Integrations\Sqns\Setting;
use App\Support\Integrations\PricingView;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class SqnsForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('')
                    ->hiddenLabel()
                    ->extraAttributes(['class' => 'self-start h-fit'])
                    ->schema([
                        Fieldset::make('Подключение SQNS')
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

                        Fieldset::make('Настройки')
                            ->schema([
                                Select::make('pipelines')
                                    ->label('Воронки SQNS')
                                    ->options(fn ($record = null): array => self::pipelineOptions($record))
                                    ->multiple()
                                    ->searchable()
                                    ->helperText('Поиск и создание сделок выполняются только в этих воронках.'),

                                Select::make('default_responsible_user_id')
                                    ->label('Ответственный по умолчанию')
                                    ->options(fn ($record = null): array => self::staffOptions($record))
                                    ->searchable(),

                                Select::make('status_id_wait')
                                    ->label('Клиент записан')
                                    ->options(fn ($record = null): array => self::statusOptions($record))
                                    ->required()
                                    ->searchable(),

                                Select::make('status_id_confirm')
                                    ->label('Клиент подтвердил')
                                    ->options(fn ($record = null): array => self::statusOptions($record))
                                    ->required()
                                    ->searchable(),

                                Select::make('status_id_came')
                                    ->label('Клиент пришёл')
                                    ->options(fn ($record = null): array => self::statusOptions($record))
                                    ->required()
                                    ->searchable(),

                                Select::make('status_id_cancel')
                                    ->label('Клиент отменил')
                                    ->options(fn ($record = null): array => self::statusOptions($record))
                                    ->required()
                                    ->searchable(),

                                Select::make('status_id_delete')
                                    ->label('Запись удалена')
                                    ->options(fn ($record = null): array => self::statusOptions($record))
                                    ->required()
                                    ->searchable(),

                                self::branchSettings(),
                            ]),

                        Section::make('Соотношение полей amoCRM')
                            ->description('Сопоставление полей контакта и сделки общее для всех филиалов.')
                            ->compact()
                            ->collapsible()
                            ->collapsed()
                            ->schema([
                                Tabs::make('Маппинг полей')
                                    ->contained(false)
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
                    ])
                    ->columnSpan(2),

                Section::make()
                    ->extraAttributes(['class' => 'self-start h-fit'])
                    ->schema([
                        Action::make('instruction')
                            ->label('Видео инструкция')
                            ->url('')
                            ->disabled()
                            ->openUrlInNewTab(),

                        Section::make()
                            ->schema([
                                TextEntry::make('pricing')
                                    ->hiddenLabel()
                                    ->html()
                                    ->state(fn ($model) => PricingView::sidebarHtml($model::$cost, showSavings: false)),
                            ]),
                    ])
                    ->compact()
                    ->columnSpan(1),
            ])
            ->columns(3);
    }

    private static function branchSettings(): Repeater
    {
        return Repeater::make('branch_settings')
            ->label('Настройки по филиалам')
            ->helperText('Без отдельных настроек филиал использует общие. В списке отображаются организации, которые SQNS уже передала в Clever.')
            ->schema([
                Select::make('organization_id')
                    ->label('Филиал')
                    ->options(fn (?Setting $record): array => self::organizationOptions($record))
                    ->searchable()
                    ->live()
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                    ->distinct()
                    ->required(),

                Select::make('pipeline_id')
                    ->label('Воронка филиала')
                    ->placeholder('Как в общих настройках')
                    ->options(fn (?Setting $record): array => self::pipelineOptions($record))
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        foreach (array_keys(Setting::STATUS_MAPPING_FIELDS) as $field) {
                            $set($field, null);
                        }
                    }),

                Select::make('default_responsible_user_id')
                    ->label('Ответственный')
                    ->placeholder('Как в общих настройках')
                    ->options(fn (?Setting $record): array => self::staffOptions($record))
                    ->searchable()
                    ->columnSpanFull(),

                ...self::branchStatusFields(),
            ])
            ->columns(2)
            ->defaultItems(0)
            ->reorderable(false)
            ->collapsible()
            ->addActionLabel('+ Добавить филиал')
            ->itemLabel(fn (array $state, ?Setting $record): ?string => self::organizationOptions($record)[$state['organization_id'] ?? ''] ?? null)
            ->columnSpanFull();
    }

    private static function branchStatusFields(): array
    {
        $fields = [];

        foreach (Setting::STATUS_MAPPING_FIELDS as $field => $label) {
            $fields[] = Select::make($field)
                ->label($label)
                ->options(fn (Get $get, ?Setting $record): array => self::statusOptions($record, (int) $get('pipeline_id')))
                ->searchable()
                ->visible(fn (Get $get): bool => filled($get('pipeline_id')))
                ->required(fn (Get $get): bool => filled($get('pipeline_id')));
        }

        return $fields;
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

    private static function statusOptions(mixed $record, int $pipelineId = 0): array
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
            ->when($pipelineId, fn ($query) => $query->where('pipeline_id', $pipelineId))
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
