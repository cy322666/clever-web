<?php

namespace App\Filament\Resources\Integrations;

use App\Filament\Resources\Integrations\DistributionResource\Pages;
use App\Helpers\Traits\SettingResource;
use App\Helpers\Traits\TenantResource;
use App\Models\amoCRM\Staff;
use App\Models\Integrations\Distribution;
use App\Services\Distribution\PercentageShares;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class DistributionResource extends Resource
{
    use TenantResource, SettingResource;

    protected static ?string $model = Distribution\Setting::class;

    protected static ?string $slug = 'integrations/distribution';

    protected static ?string $recordTitleAttribute = 'Распределение';

    public static function getTransactions(): int
    {
        return Distribution\Transaction::query()->count();
    }

    public static function form(Schema $schema): Schema
    {
        $staffNames = Staff::query()->where('user_id', Auth::id())->pluck('name', 'staff_id')->all();
        $byPercentage = fn (Get $get): bool => $get('strategy') === Distribution\Setting::STRATEGY_PERCENTAGE;

        $queues = Repeater::make('settings');

        return $schema
            ->schema([
                Actions::make([
                    $queues->getCollapseAllAction()
                        ->alpineClickHandler("\$dispatch('repeater-collapse', \$statePath + '.settings')"),
                    $queues->getExpandAllAction()
                        ->alpineClickHandler("\$dispatch('repeater-expand', \$statePath + '.settings')"),
                ])
                    ->key('queueControls')
                    ->visibleJs("Object.keys(\$get('settings') ?? {}).length > 1")
                    ->columnSpanFull(),

                Group::make()
                    ->schema([

                        $queues
                            ->collapseAllAction(fn (Action $action) => $action->hidden())
                            ->expandAllAction(fn (Action $action) => $action->hidden())
                            ->helperText('В amoCRM добавьте действие «Распределение Clever» на нужный этап воронки и выберите очередь.')
                            ->label('')
                            ->hiddenLabel()
                            ->extraAttributes(['class' => 'distribution-queue-list'])
                            ->schema([
                                Hidden::make('queue_uuid')
                                    ->default(fn() => (string)Str::uuid()),

                                TextInput::make('name')
                                    ->label('Название')
                                    ->hint('Для различения очередей')
                                    ->live(onBlur: true),

//                                Forms\Components\Select::make('field_amo')
//                                    ->label('Поле из amoCRM')
//                                    ->options(Auth::user()->amocrm_fields()->pluck('name', 'id'))
//                                    ->required(),

                                Select::make('strategy')
                                    ->label('Тип распределения')
                                    ->options([
                                        Distribution\Setting::STRATEGY_ROTATION => 'По очереди',
                                        Distribution\Setting::STRATEGY_RANDOM   => 'Вразброс',
                                        Distribution\Setting::STRATEGY_PERCENTAGE => 'По процентам',
                                    ])
                                    ->live()
                                    ->required(),

                                Radio::make('schedule')
                                    ->label('Учитывать график')
                                    ->options([
                                        'schedule_yes' => 'Да',
                                        'schedule_no'  => 'Нет',
                                    ])
                                    ->required(),

                                Radio::make('check_active')
                                    ->label('Учитывать активные сделки')
                                    ->options([
                                        'yes' => 'Да',
                                        'no'  => 'Нет',
                                    ])
                                    ->required(),

                                Radio::make('update_tasks')
                                    ->label('Менять в задачах')
                                    ->options([
                                        'yes' => 'Да',
                                        'no'  => 'Нет',
                                    ])
                                    ->required(),

                                Radio::make('update_contact_company')
                                    ->label('Менять в контакте/компании')
                                    ->options([
                                        'yes' => 'Да',
                                        'no'  => 'Нет',
                                    ])
                                    ->required(),

                                Select::make('staffs')
                                    ->label('Сотрудники')
                                    ->multiple()
                                    ->options($staffNames)
                                    ->searchable()
                                    ->live()
                                    ->required($byPercentage),

                                ViewField::make('percentages')
                                    ->label('Доли сотрудников')
                                    ->visible(fn (Get $get): bool => $byPercentage($get) && filled($get('staffs')))
                                    ->view('filament.integrations.distribution.percentages', fn (Get $get) => [
                                        'names' => $staffNames,
                                        'ids' => $get->array('staffs'),
                                    ])
                                    ->default([])
                                    ->formatStateUsing(fn ($state): array => is_array($state) ? $state : [])
                                    ->required()
                                    ->validationMessages(['required' => 'Укажите долю каждого сотрудника.'])
                                    ->rule(fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                        if (PercentageShares::weights($get->array('staffs'), $value) === null) {
                                            $fail('Укажите долю каждого сотрудника от 0 до 100%. Сумма должна быть 100%.');
                                        }
                                    })
                                    ->dehydrateStateUsing(fn (Get $get, mixed $state): array => array_map(
                                        fn (int $weight) => $weight / 100,
                                        PercentageShares::weights($get->array('staffs'), $state) ?? [],
                                    )),
                            ])
                            ->columns()
                            ->itemLabel(function (array $state, int $index): string {
                                $name = trim((string)($state['name'] ?? ''));

                                return 'Очередь ' . ($index + 1) . ($name !== '' ? ' · ' . $name : '');
                            })
                            ->collapsible()
                            ->defaultItems(1)
                            ->reorderable(false)
                            ->reorderableWithDragAndDrop(false)
                            ->addActionLabel('+ Добавить очередь')
                    ])->columnSpan(2),

                Section::make()
                    ->compact()
                    ->dense()
                    ->extraAttributes(['class' => 'self-start h-fit'])
                    ->schema([
                        Actions::make([
                            Action::make('instruction')
                                ->label('Инструкция')
                                ->icon('heroicon-o-book-open')
                                ->color('gray')
                                ->modalHeading('Как настроить распределение')
                                ->modalWidth(Width::Large)
                                ->modalContent(fn () => view('filament.integrations.distribution.instructions'))
                                ->modalSubmitAction(false)
                                ->modalCancelAction(false),
                        ])->key('guide')->fullWidth(),

                        Actions::make([
                            Action::make('pricing')
                                ->label('Тарифы')
                                ->icon('heroicon-o-tag')
                                ->color('gray')
                                ->modalHeading('Тарифы распределения')
                                ->modalWidth(Width::TwoExtraLarge)
                                ->extraModalWindowAttributes(['class' => 'sqns-pricing-modal distribution-pricing-modal'])
                                ->modalContent(fn () => view('filament.integrations.distribution.pricing', [
                                    'prices' => Distribution\Setting::$cost,
                                ]))
                                ->modalSubmitAction(false)
                                ->modalCancelAction(false),
                        ])->key('tariffs')->fullWidth(),

                        Actions::make([
                            Action::make('support')
                                ->label('Оплатить виджет')
                                ->icon('heroicon-o-chat-bubble-left-right')
                                ->color('gray')
                                ->url('https://t.me/cleverplatform_support_bot', shouldOpenInNewTab: true),
                        ])->key('distribution_support')->fullWidth(),
                    ])
                    ->columnSpan(1),

            ])->columns(3);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                //
            ])
            ->filters([
                //
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'edit' => Pages\EditDistribution::route('/{record}/edit'),
        ];
    }

    public static function clearTransactions(int $days = 7): bool
    {
        app(\App\Services\Core\IntegrationHistoryPruner::class)->prune('distribution', $days);

        return true;
    }
}
