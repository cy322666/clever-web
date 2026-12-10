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
use Filament\Forms\Components\Toggle;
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

                        Section::make('Основной филиал')
                            ->description(fn (?Setting $record): ?string => $record?->organization_id
                                ? ($record->organization_name ?: 'Филиал №'.$record->organization_id)
                                : null)
                            ->compact()
                            ->columns(2)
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

                                ...self::statusFields(),

                                self::fieldMappingSection(),
                            ]),

                        self::branchSettings(),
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

                        Action::make('pricing')
                            ->label('Тарифы')
                            ->modalHeading('Тарифы SQNS')
                            ->modalWidth('md')
                            ->modalContent(fn () => PricingView::sidebarHtml(Setting::$cost, showSavings: false))
                            ->modalSubmitAction(false)
                            ->modalCancelActionLabel('Закрыть'),
                    ])
                    ->compact()
                    ->columnSpan(1),
            ])
            ->columns(3);
    }

    private static function branchSettings(): Repeater
    {
        return Repeater::make('branch_settings')
            ->label('Дополнительные филиалы')
            ->helperText('Настройте здесь филиалы, визиты которых нужно передавать в amoCRM. Если филиал ещё не появился в списке, загрузите визиты и обновите страницу.')
            ->schema([
                Select::make('organization_id')
                    ->label('Филиал')
                    ->options(fn (?Setting $record, mixed $state): array => self::additionalOrganizationOptions($record, (int) $state))
                    ->searchable()
                    ->live()
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                    ->distinct()
                    ->required(),

                Select::make('pipeline_id')
                    ->label('Воронка филиала')
                    ->placeholder('Как в основном филиале')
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
                    ->placeholder('Как в основном филиале')
                    ->options(fn (?Setting $record): array => self::staffOptions($record))
                    ->searchable()
                    ->columnSpanFull(),

                ...self::statusFields(forBranch: true),

                Toggle::make('use_custom_field_mappings')
                    ->label('Свои соответствия полей amoCRM')
                    ->helperText('По умолчанию используются соответствия основного филиала.')
                    ->default(false)
                    ->live()
                    ->columnSpanFull(),

                self::fieldMappingSection(forBranch: true),
            ])
            ->columns(2)
            ->defaultItems(0)
            ->reorderable(false)
            ->collapsible()
            ->addActionLabel('+ Добавить филиал')
            ->itemLabel(fn (array $state, ?Setting $record): ?string => self::organizationOptions($record)[$state['organization_id'] ?? ''] ?? null)
            ->columnSpanFull();
    }

    private static function statusFields(bool $forBranch = false): array
    {
        $fields = [];

        foreach (Setting::STATUS_MAPPING_FIELDS as $field => $label) {
            $select = Select::make($field)
                ->label($label)
                ->searchable();

            if ($forBranch) {
                $select
                    ->options(fn (Get $get, ?Setting $record): array => self::statusOptions($record, (int) $get('pipeline_id')))
                    ->visible(fn (Get $get): bool => filled($get('pipeline_id')))
                    ->required(fn (Get $get): bool => filled($get('pipeline_id')));
            } else {
                $select
                    ->options(fn (?Setting $record): array => self::statusOptions($record))
                    ->required();
            }

            $fields[] = $select;
        }

        return $fields;
    }

    private static function organizationOptions(?Setting $record): array
    {
        return $record?->exists ? $record->organizationOptions() : [];
    }

    private static function additionalOrganizationOptions(?Setting $record, int $selectedId): array
    {
        $options = self::organizationOptions($record);
        $primaryId = (int) $record?->organization_id;

        if ($primaryId && ($selectedId !== $primaryId || $record->branchSettings($primaryId) === [])) {
            unset($options[$primaryId]);
        }

        return $options;
    }

    private static function fieldMappingSection(bool $forBranch = false): Section
    {
        $tabs = Tabs::make('Соответствия полей')
            ->contained(false)
            ->tabs([
                Tab::make('Сделка')
                    ->icon('heroicon-o-briefcase')
                    ->schema([self::mappingRepeater('fields_lead', 'leads', '+ Добавить поле сделки')]),

                Tab::make('Контакт')
                    ->icon('heroicon-o-user')
                    ->schema([self::mappingRepeater('fields_contact', 'contacts', '+ Добавить поле контакта')]),
            ]);

        $section = Section::make('Соответствия полей amoCRM')
            ->compact()
            ->collapsible()
            ->columnSpanFull()
            ->schema([$tabs]);

        if ($forBranch) {
            return $section->visible(fn (Get $get): bool => (bool) $get('use_custom_field_mappings'));
        }

        $tabs->persistTabInQueryString('sqns-fields-tab');

        return $section->collapsed();
    }

    private static function mappingRepeater(string $name, string $entityType, string $addLabel): Repeater
    {
        return Repeater::make($name)
            ->hiddenLabel()
            ->schema([
                Select::make('field_sqns')
                    ->label('SQNS')
                    ->searchable()
                    ->options(Setting::sourceFieldOptions()),

                Select::make('field_amo')
                    ->label('amoCRM')
                    ->searchable()
                    ->options(fn (?Setting $record): array => self::fieldOptions($record, $entityType)),
            ])
            ->columns(2)
            ->defaultItems(0)
            ->reorderable(false)
            ->addActionLabel($addLabel);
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
