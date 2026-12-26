<?php

namespace App\Filament\Resources\Integrations\Distribution\ScheduleResource\Widgets;

use App\Models\amoCRM\Staff;
use App\Models\Integrations\Distribution\Setting as DistributionSetting;
use App\Services\Distribution\ScheduleDayPreview;
use App\Services\Distribution\ScheduleSettingsService;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class DistributionScheduleCalendar extends Widget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    protected static bool $isLazy = false;

    protected string $view = 'filament.integrations.distribution.schedule-calendar';

    protected int | string | array $columnSpan = 'full';

    #[Locked]
    public ?string $scheduleQueue = null;

    #[Locked]
    public string $displayDate;

    #[Locked]
    public string $calendarView = 'week';

    public function mount(?string $queue = null): void
    {
        $options = $this->queueOptions();
        $sessionKey = 'distribution.schedule.queue.' . Auth::id();
        $requested = $queue ?? request()->query('queue');
        $previous = session($sessionKey);

        $this->scheduleQueue = match (true) {
            is_string($requested) && array_key_exists($requested, $options) => $requested,
            is_string($previous) && array_key_exists($previous, $options) => $previous,
            default => $options === [] ? null : (string)array_key_first($options),
        };

        if ($this->scheduleQueue !== null) {
            session([$sessionKey => $this->scheduleQueue]);
        }

        $this->displayDate = CarbonImmutable::today()->toDateString();
    }

    public function setCalendarView(string $view): void
    {
        abort_unless(in_array($view, ['week', 'month'], true), 422);

        $this->calendarView = $view;
    }

    public function movePeriod(int $direction): void
    {
        abort_unless(in_array($direction, [-1, 1], true), 422);

        $date = CarbonImmutable::parse($this->displayDate);
        $this->displayDate = ($this->calendarView === 'month'
            ? $date->addMonthsNoOverflow($direction)
            : $date->addWeeks($direction))->toDateString();
    }

    public function goToToday(): void
    {
        $this->displayDate = CarbonImmutable::today()->toDateString();
        $this->calendarView = 'week';
    }

    protected function getViewData(): array
    {
        $queue = $this->selectedQueue();
        $date = CarbonImmutable::parse($this->displayDate)->locale('ru');
        $isMonth = $this->calendarView === 'month';
        $start = $isMonth ? $date->startOfMonth() : $date->startOfWeek(CarbonImmutable::MONDAY);
        $end = $isMonth ? $date->endOfMonth()->startOfDay() : $start->addDays(6);
        $today = CarbonImmutable::today()->toDateString();
        $days = [];

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $days[] = [
                'date' => $day->toDateString(),
                'label' => $day->isoFormat('dd, DD.MM'),
                'full_label' => $day->isoFormat('dddd, D MMMM YYYY'),
                'today' => $day->toDateString() === $today,
                'weekend' => $day->isWeekend(),
            ];
        }

        $staffs = $this->selectedStaffQuery($queue)->with(['schedule' => function ($query) use ($queue): void {
            if ($queue['queue_uuid'] !== null) {
                $query->where('queue_uuid', $queue['queue_uuid']);
            } else {
                $query->whereNull('queue_uuid')->where('template', $queue['template']);
            }
        }])->orderBy('group_name')->orderBy('name')->get();

        $rows = $staffs->map(function (Staff $staff) use ($days): array {
            $preview = new ScheduleDayPreview($staff->schedule?->settings, $this->scheduleSettings());

            return [
                'id' => $staff->id,
                'name' => $this->staffName($staff),
                'timezone' => $preview->timezone,
                'configured' => $preview->isConfigured(),
                'days' => array_map(fn (array $day): array => $preview->forDate($day['date']), $days),
            ];
        });

        return [
            'queue' => $queue,
            'period' => $isMonth ? $date->isoFormat('MMMM YYYY') : $start->format('d.m') . ' - ' . $end->format('d.m.Y'),
            'days' => $days,
            'rows' => $rows,
        ];
    }

    public function editDayAction(): Action
    {
        return Action::make('editDay')
            ->modalHeading(fn (array $arguments): string => CarbonImmutable::parse($arguments['date'])
                ->locale('ru')->isoFormat('D MMMM YYYY'))
            ->modalDescription(function (array $arguments): string {
                [$staff, , $preview] = $this->dayActionContext($arguments);

                return $this->staffName($staff) . ' · ' . $preview->timezone . '. Изменится только этот день.';
            })
            ->modalSubmitActionLabel('Сохранить')
            ->schema([
                Radio::make('day_mode')
                    ->label('Режим дня')
                    ->options(['hours' => 'Задать часы', 'off' => 'Выходной', 'schedule' => 'По расписанию'])
                    ->required()
                    ->live(),
                Repeater::make('periods')
                    ->label('Рабочие часы')
                    ->visible(fn (callable $get): bool => $get('day_mode') === 'hours')
                    ->minItems(1)
                    ->maxItems(24)
                    ->columns(2)
                    ->reorderable(false)
                    ->addActionLabel('Добавить интервал')
                    ->schema([
                            TimePicker::make('from')->label('С')->seconds(false)->required(),
                            TimePicker::make('to')->label('До')->seconds(false)->required(),
                    ])
                    ->helperText('00:00 в поле «До» означает конец выбранного дня.'),
            ])
            ->fillForm(function (array $arguments): array {
                [, , $preview, $date] = $this->dayActionContext($arguments);
                $day = $preview->forDate($date);

                return [
                    'day_mode' => $day['override'] && $day['periods'] === [] ? 'off' : 'hours',
                    'periods' => $day['periods'] ?: [['from' => '09:00', 'to' => '18:00']],
                ];
            })
            ->action(function (array $data, array $arguments): void {
                [$staff, $queue, , $date] = $this->dayActionContext($arguments);
                $periods = match ($data['day_mode']) {
                    'hours' => $data['periods'],
                    'off' => [],
                    'schedule' => null,
                };

                try {
                    $this->scheduleSettings()->replaceDayHours($staff, $date, $periods, $queue['queue_uuid'], $queue['template']);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages([
                        $this->getMountedActionSchema()->getStatePath() . '.periods' => $exception->validator->errors()->first(),
                    ]);
                }

                Notification::make()->title('График на день сохранён')->success()->send();
            });
    }

    public function applyCycleAction(): Action
    {
        return $this->bulkScheduleAction('applyCycle', 'cycle_2_2', '2/2');
    }

    public function applyWeekdaysAction(): Action
    {
        return $this->bulkScheduleAction('applyWeekdays', 'weekdays_5_2', '5/2');
    }

    private function bulkScheduleAction(string $name, string $preset, string $label): Action
    {
        $description = $preset === 'weekdays_5_2' ? 'Смены с понедельника по пятницу. ' : '';

        return Action::make($name)
            ->label("Настроить {$label}")
            ->icon('heroicon-o-calendar-days')
            ->modalHeading("График {$label} для сотрудников")
            ->modalDescription($description . 'Заменит базовый график выбранных сотрудников в этой очереди. Разовые правки сохранятся в тех же местных часах.')
            ->modalSubmitActionLabel("Применить {$label}")
            ->disabled(fn (): bool => !$this->selectedStaffQuery()->exists())
            ->databaseTransaction()
            ->schema([
                CheckboxList::make('staff_ids')
                    ->label('Сотрудники')
                    ->options(fn (): array => $this->staffOptions())
                    ->searchable()
                    ->bulkToggleable()
                    ->required(),
                DatePicker::make('quick_anchor_date')
                    ->visible($preset === 'cycle_2_2')
                    ->label('Первый рабочий день')
                    ->helperText('Первый из двух рабочих дней. Для второй бригады выберите дату на два дня позже.')
                    ->required(),
                Select::make('timezone')
                    ->label('Часовой пояс')
                    ->options(fn (): array => $this->scheduleSettings()->timezoneOptions())
                    ->default(fn (): string => $this->scheduleSettings()->timezone(null))
                    ->searchable()
                    ->required(),
                TimePicker::make('quick_from')->label('Начало смены')->seconds(false)->default('09:00')->required(),
                TimePicker::make('quick_to')->label('Конец смены')->seconds(false)->default('18:00')->different('quick_from')->required(),
            ])
            ->action(function (array $data) use ($preset, $label): void {
                $queue = $this->selectedQueue();
                $ids = array_values(array_unique($data['staff_ids']));
                $staffs = $this->selectedStaffQuery($queue)->whereKey($ids)->get();
                if ($staffs->count() !== count($ids)) {
                    throw ValidationException::withMessages([
                        $this->getMountedActionSchema()->getStatePath() . '.staff_ids' => 'Выберите сотрудников этой очереди.',
                    ]);
                }

                $service = $this->scheduleSettings();
                $payload = $service->buildPayload([...$data, 'quick_preset' => $preset]);

                foreach ($staffs as $staff) {
                    $service->saveRecurringForStaff($staff, $payload, $queue['queue_uuid'], $queue['template']);
                }

                Notification::make()->title("График {$label} сохранён")->success()->send();
            });
    }

    public function configureScheduleAction(): Action
    {
        return Action::make('configureSchedule')
            ->label('График сотрудника')
            ->slideOver()
            ->modalWidth('5xl')
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->schema($this->scheduleFormSchema())
            ->fillForm(fn (array $arguments): array => $this->scheduleActionDataForStaff(
                isset($arguments['staff_id'])
                    ? (int)$arguments['staff_id']
                    : $this->selectedStaffQuery()->orderBy('group_name')->orderBy('name')->value('id'),
            ))
            ->action(function (array $data): void {
                $staff = $this->selectedStaffQuery()->find($data['staff_id'] ?? null);
                if (!$staff) {
                    Notification::make()->title('Выберите сотрудника')->danger()->send();

                    return;
                }

                $queue = $this->selectedQueue();
                $this->scheduleSettings()->saveForStaff(
                    $staff,
                    $this->scheduleSettings()->buildPayload($data),
                    $queue['queue_uuid'],
                    $queue['template'],
                );

                Notification::make()->title('График сохранён')->success()->send();
            });
    }

    private function dayActionContext(array $arguments): array
    {
        $valid = validator($arguments, [
            'staff_id' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
        ])->validate();
        $queue = $this->selectedQueue();
        $staff = $this->selectedStaffQuery($queue)->findOrFail($valid['staff_id']);

        return [
            $staff,
            $queue,
            new ScheduleDayPreview($this->selectedScheduleSettings($staff, $queue), $this->scheduleSettings()),
            $valid['date'],
        ];
    }

    private function staffName(Staff $staff): string
    {
        return $staff->name ?: ('Сотрудник #' . $staff->staff_id);
    }

    private function staffGroupName(Staff $staff): string
    {
        return trim((string)$staff->group_name) ?: 'Без отдела';
    }

    /**
     * @return array{key: string|null, label: string, queue_uuid: string|null, template: int|null, staffs: array<int, int>}
     */
    private function selectedQueue(): array
    {
        return $this->distributionQueues()[$this->scheduleQueue] ?? [
            'key' => null,
            'label' => 'Очередь не выбрана',
            'queue_uuid' => null,
            'template' => null,
            'staffs' => [],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function queueOptions(): array
    {
        return collect($this->distributionQueues())
            ->mapWithKeys(fn(array $queue): array => [$queue['key'] => $queue['label']])
            ->all();
    }

    /**
     * @return array<string, array{key: string, label: string, queue_uuid: string|null, template: int|null, staffs: array<int, int>}>
     */
    private function distributionQueues(): array
    {
        $setting = DistributionSetting::query()
            ->where('user_id', Auth::id())
            ->latest('id')
            ->first(['settings']);

        $settings = json_decode($setting?->settings ?? '[]', true);

        if (!is_array($settings)) {
            return [];
        }

        $queues = [];

        foreach ($settings as $index => $queue) {
            if (!is_array($queue)) {
                continue;
            }

            $queueUuid = is_string($queue['queue_uuid'] ?? null) && $queue['queue_uuid'] !== ''
                ? $queue['queue_uuid']
                : null;
            $key = $queueUuid ?? (string)$index;
            $queues[$key] = [
                'key' => $key,
                'label' => $this->queueLabel($queue, (int)$index),
                'queue_uuid' => $queueUuid,
                'template' => (int)$index,
                'staffs' => array_values(array_filter(array_map('intval', (array)($queue['staffs'] ?? [])))),
            ];
        }

        return $queues;
    }

    private function queueLabel(array $queue, int $index): string
    {
        $name = trim((string)($queue['name'] ?? ''));
        $strategy = match ((string)($queue['strategy'] ?? '')) {
            DistributionSetting::STRATEGY_ROTATION => 'по очереди',
            DistributionSetting::STRATEGY_RANDOM => 'вразброс',
            DistributionSetting::STRATEGY_PERCENTAGE => 'по процентам',
            DistributionSetting::STRATEGY_SCHEDULE => 'по графику',
            default => null,
        };

        return trim(($name !== '' ? $name : 'Очередь #' . ($index + 1)) . ($strategy ? ' · ' . $strategy : ''));
    }

    private function scheduleFormSchema(): array
    {
        return [
            Select::make('staff_id')
                ->label('Сотрудник')
                ->options(fn(): array => $this->staffOptions())
                ->searchable()
                ->required()
                ->native(false)
                ->live()
                ->afterStateUpdated(function (mixed $state, callable $set): void {
                    foreach ($this->scheduleActionDataForStaff((int)$state) as $key => $value) {
                        if ($key === 'staff_id') {
                            continue;
                        }

                        $set($key, $value);
                    }
                }),

            Section::make('Быстрая настройка')
                ->schema([
                    Select::make('quick_preset')
                        ->label('Шаблон')
                        ->options([
                            'always' => 'Всегда работает',
                            'cycle_2_2' => '2/2',
                            'cycle_3_3' => '3/3',
                            'weekdays_5_2' => '5/2 (пн-пт)',
                        ])
                        ->default('cycle_2_2')
                        ->required()
                        ->native(false)
                        ->live(),

                    Select::make('timezone')
                        ->label('Часовой пояс')
                        ->options(fn(): array => $this->scheduleSettings()->timezoneOptions())
                        ->default(config('app.timezone') ?: 'Europe/Moscow')
                        ->required()
                        ->searchable()
                        ->native(false),

                    TimePicker::make('quick_from')
                        ->label('Начало смены')
                        ->seconds(false)
                        ->native(false)
                        ->visible(
                            fn(callable $get): bool => !$get('advanced_mode') && $get('quick_preset') !== 'always'
                        )
                        ->required(
                            fn(callable $get): bool => !$get('advanced_mode') && $get('quick_preset') !== 'always'
                        ),

                    TimePicker::make('quick_to')
                        ->label('Конец смены')
                        ->seconds(false)
                        ->native(false)
                        ->visible(
                            fn(callable $get): bool => !$get('advanced_mode') && $get('quick_preset') !== 'always'
                        )
                        ->required(
                            fn(callable $get): bool => !$get('advanced_mode') && $get('quick_preset') !== 'always'
                        ),

                    DatePicker::make('quick_anchor_date')
                        ->label('Старт цикла')
                        ->native(false)
                        ->visible(
                            fn(callable $get): bool => !$get('advanced_mode')
                                && in_array($get('quick_preset'), ['cycle_2_2', 'cycle_3_3'], true)
                        )
                        ->required(
                            fn(callable $get): bool => !$get('advanced_mode')
                                && in_array($get('quick_preset'), ['cycle_2_2', 'cycle_3_3'], true)
                        ),

                    Toggle::make('advanced_mode')
                        ->label('Расширенный режим')
                        ->default(false)
                        ->live(),
                ])
                ->columns(2),

            Section::make('Расширенный график')
                ->visible(fn(callable $get): bool => (bool)$get('advanced_mode'))
                ->schema([
                    Select::make('mode')
                        ->label('Режим')
                        ->options([
                            'always' => 'Всегда работает',
                            'weekly' => 'По неделе',
                            'cycle' => 'Цикл',
                        ])
                        ->default('weekly')
                        ->required()
                        ->native(false)
                        ->live(),

                    Repeater::make('weekly_rules')
                        ->label('Правила недели')
                        ->visible(fn(callable $get): bool => $get('mode') === 'weekly')
                        ->schema([
                            Select::make('day')
                                ->label('День')
                                ->options([
                                    1 => 'Понедельник',
                                    2 => 'Вторник',
                                    3 => 'Среда',
                                    4 => 'Четверг',
                                    5 => 'Пятница',
                                    6 => 'Суббота',
                                    7 => 'Воскресенье',
                                ])
                                ->required(),

                            TimePicker::make('from')
                                ->label('Начало')
                                ->seconds(false)
                                ->native(false)
                                ->required(),

                            TimePicker::make('to')
                                ->label('Конец')
                                ->seconds(false)
                                ->native(false)
                                ->required(),
                        ])
                        ->columns()
                        ->collapsible()
                        ->defaultItems(1)
                        ->reorderable(false)
                        ->reorderableWithDragAndDrop(false)
                        ->addActionLabel('+ Добавить правило дня'),

                    Section::make('Цикл')
                        ->visible(fn(callable $get): bool => $get('mode') === 'cycle')
                        ->schema([
                            DatePicker::make('cycle_anchor_date')
                                ->label('Старт цикла')
                                ->native(false)
                                ->required(),

                            TimePicker::make('cycle_from')
                                ->label('Начало смены')
                                ->seconds(false)
                                ->native(false)
                                ->required(),

                            TimePicker::make('cycle_to')
                                ->label('Конец смены')
                                ->seconds(false)
                                ->native(false)
                                ->required(),

                            Select::make('cycle_work_days')
                                ->label('Рабочих дней')
                                ->options(array_combine(range(1, 14), range(1, 14)))
                                ->required(),

                            Select::make('cycle_rest_days')
                                ->label('Выходных дней')
                                ->options(array_combine(range(1, 14), range(1, 14)))
                                ->required(),
                        ])
                        ->columns(2),
                ]),

            Section::make('Исключения')
                ->schema([
                    Repeater::make('exceptions')
                        ->hiddenLabel()
                        ->schema([
                            DateTimePicker::make('from')
                                ->label('С')
                                ->native(false)
                                ->required(),

                            DateTimePicker::make('to')
                                ->label('По')
                                ->native(false)
                                ->required(),

                            Radio::make('type')
                                ->label('Правило')
                                ->options([
                                    'free' => 'Не работает',
                                    'work' => 'Работает',
                                ])
                                ->required(),
                        ])
                        ->columns()
                        ->collapsible()
                        ->defaultItems(0)
                        ->reorderable(false)
                        ->reorderableWithDragAndDrop(false)
                        ->addActionLabel('+ Добавить исключение'),
                ]),
        ];
    }

    private function scheduleActionDataForStaff(?int $staffId): array
    {
        $staff = $staffId
            ? $this->selectedStaffQuery()->find($staffId)
            : null;

        return [
            'staff_id' => $staff?->id,
            ...$this->scheduleSettings()->prepareFormData($staff ? $this->selectedScheduleSettings($staff) : null),
        ];
    }

    private function staffOptions(): array
    {
        return $this->selectedStaffQuery()->orderBy('group_name')->orderBy('name')->get()
            ->mapWithKeys(fn(Staff $staff): array => [
                $staff->id => $this->staffName($staff) . ' · ' . $this->staffGroupName($staff),
            ])
            ->all();
    }

    private function activeStaffQuery(): Builder
    {
        return Staff::query()
            ->where('user_id', Auth::id())
            ->where('active', true);
    }

    private function selectedStaffQuery(?array $queue = null): Builder
    {
        $staffIds = ($queue ?? $this->selectedQueue())['staffs'];

        return $this->activeStaffQuery()
            ->when(
                $staffIds !== [],
                fn(Builder $query): Builder => $query->whereIn('staff_id', $staffIds),
                fn(Builder $query): Builder => $query->whereRaw('1 = 0'),
            );
    }

    private function scheduleSettings(): ScheduleSettingsService
    {
        return app(ScheduleSettingsService::class);
    }

    private function selectedScheduleSettings(Staff $staff, ?array $queue = null): ?string
    {
        $queue ??= $this->selectedQueue();

        return $this->scheduleSettings()->settingsForStaff(
            $staff,
            $queue['queue_uuid'] ?? null,
            $queue['template'] ?? null,
        );
    }
}
