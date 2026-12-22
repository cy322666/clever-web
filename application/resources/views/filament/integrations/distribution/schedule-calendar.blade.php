<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">График очереди: {{ $queue['label'] }}</x-slot>
        <x-slot name="description">Нажмите на день в строке сотрудника, чтобы задать рабочие часы.</x-slot>
        @if ($rows->isNotEmpty())
            <x-slot name="afterHeader">
                <x-filament::actions :actions="[$this->applyCycleAction, $this->applyWeekdaysAction]" />
            </x-slot>
        @endif

        <div class="distribution-calendar">
            @if ($rows->isEmpty())
                <div class="distribution-calendar__empty">
                    <strong>{{ $queue['key'] === null ? 'Нет очередей распределения' : 'В очереди нет активных сотрудников' }}</strong>
                    <p>Добавьте сотрудников в очередь через «Настройки».</p>
                </div>
            @else
                <div class="distribution-calendar__toolbar" aria-label="Период графика">
                    <div class="distribution-calendar__controls">
                        <x-filament::icon-button icon="heroicon-o-chevron-left" color="gray" label="Предыдущий период" wire:click="movePeriod(-1)" />
                        <x-filament::button color="gray" size="sm" wire:click="goToToday">Сегодня</x-filament::button>
                        <x-filament::icon-button icon="heroicon-o-chevron-right" color="gray" label="Следующий период" wire:click="movePeriod(1)" />
                    </div>
                    <strong aria-live="polite">{{ $period }}</strong>
                    <div class="distribution-calendar__controls" role="group" aria-label="Вид графика">
                        <button type="button" class="distribution-calendar__view" aria-pressed="{{ $calendarView === 'week' ? 'true' : 'false' }}" wire:click="setCalendarView('week')">Неделя</button>
                        <button type="button" class="distribution-calendar__view" aria-pressed="{{ $calendarView === 'month' ? 'true' : 'false' }}" wire:click="setCalendarView('month')">Месяц</button>
                    </div>
                </div>

                <div class="distribution-calendar__scroll" role="region" aria-label="График по дням" tabindex="0">
                    <table class="distribution-calendar__table">
                        <thead>
                            <tr>
                                <th scope="col" class="distribution-calendar__person">Сотрудник</th>
                                @foreach ($days as $day)
                                    <th scope="col" @class(['distribution-calendar__today' => $day['today'], 'distribution-calendar__weekend' => $day['weekend']])
                                        @if ($day['today']) aria-current="date" @endif>
                                        <time datetime="{{ $day['date'] }}" title="{{ $day['full_label'] }}">{{ $day['label'] }}</time>
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="distribution-staff-{{ $row['id'] }}">
                                    <th scope="row" class="distribution-calendar__person">
                                        <button type="button" class="distribution-calendar__name"
                                            wire:click="mountAction('configureSchedule', { staff_id: {{ $row['id'] }} })"
                                            title="Настроить график сотрудника">{{ $row['name'] }}</button>
                                        <small>{{ $row['timezone'] }}</small>
                                    </th>
                                    @foreach ($days as $index => $day)
                                        @php($cell = $row['days'][$index])
                                        <td wire:key="distribution-day-{{ $row['id'] }}-{{ $day['date'] }}"
                                            @class(['distribution-calendar__today' => $day['today'], 'distribution-calendar__weekend' => $day['weekend']])>
                                            <button type="button" class="distribution-calendar__day"
                                                wire:click="mountAction('editDay', { staff_id: {{ $row['id'] }}, date: '{{ $day['date'] }}' })"
                                                aria-label="{{ $row['name'] }}, {{ $day['full_label'] }}: настроить часы"
                                                title="Настроить часы">
                                                @forelse ($cell['periods'] as $hours)
                                                    <span @class(['distribution-calendar__hours', 'distribution-calendar__hours--override' => $cell['override']])>
                                                        {{ $hours['from'] }} - {{ $hours['to'] === '00:00' ? '24:00' : $hours['to'] }}
                                                    </span>
                                                @empty
                                                    <span class="distribution-calendar__no-hours">{{ $row['configured'] ? 'Выходной' : '+ Часы' }}</span>
                                                @endforelse
                                            </button>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </x-filament::section>

    <x-filament-actions::modals />

    @once
        <style>
            .distribution-calendar {
                --schedule-border: #e7e5e4;
                --schedule-surface: #fff;
                --schedule-subtle: #fafaf9;
                --schedule-muted: #57534e;
                --schedule-accent: #c2410c;
                --schedule-hover: #fff7ed;
                --schedule-today: #fff4e5;
                --schedule-hours: #ffedd5;
                --schedule-override: #fed7aa;
            }
            .dark .distribution-calendar {
                --schedule-border: #3c3835;
                --schedule-surface: #1c1917;
                --schedule-subtle: #24211e;
                --schedule-muted: #b7b0aa;
                --schedule-accent: #fdba74;
                --schedule-hover: #33251e;
                --schedule-today: #39271d;
                --schedule-hours: #492a1a;
                --schedule-override: #5b321d;
            }
            .distribution-calendar__toolbar,
            .distribution-calendar__controls {
                display: flex;
                align-items: center;
                gap: .5rem;
            }
            .distribution-calendar__toolbar {
                flex-wrap: wrap;
                justify-content: space-between;
                gap: .75rem;
                margin-bottom: 1rem;
                font-size: .875rem;
            }
            .distribution-calendar__view {
                border: 1px solid var(--schedule-border);
                border-radius: .5rem;
                padding: .375rem .65rem;
                color: var(--schedule-muted);
                font: inherit;
                cursor: pointer;
            }
            .distribution-calendar__view[aria-pressed="true"] {
                background: var(--schedule-hours);
                color: var(--schedule-accent);
                font-weight: 700;
            }
            .distribution-calendar__scroll {
                max-width: 100%;
                overflow: auto;
                border: 1px solid var(--schedule-border);
                border-radius: .625rem;
            }
            .distribution-calendar__table {
                width: 100%;
                border-collapse: separate;
                border-spacing: 0;
                font-size: .8125rem;
            }
            .distribution-calendar__table :is(th, td) {
                border-right: 1px solid var(--schedule-border);
                border-bottom: 1px solid var(--schedule-border);
            }
            .distribution-calendar__table tr > :last-child { border-right: 0; }
            .distribution-calendar__table tbody tr:last-child > * { border-bottom: 0; }
            .distribution-calendar__table thead th {
                min-width: 6.5rem;
                padding: .625rem .5rem;
                background: var(--schedule-subtle);
                color: var(--schedule-muted);
                text-align: center;
                white-space: nowrap;
            }
            .distribution-calendar__table .distribution-calendar__person {
                position: sticky;
                z-index: 1;
                inset-inline-start: 0;
                width: 12rem;
                min-width: 12rem;
                padding: .625rem .75rem;
                background: var(--schedule-surface);
                text-align: left;
            }
            .distribution-calendar__table thead .distribution-calendar__person { background: var(--schedule-subtle); }
            .distribution-calendar__table .distribution-calendar__weekend { background: var(--schedule-subtle); }
            .distribution-calendar__table .distribution-calendar__today { background: var(--schedule-today); }
            .distribution-calendar__name {
                display: block;
                color: var(--schedule-accent);
                font: inherit;
                font-weight: 700;
                text-align: start;
                cursor: pointer;
                overflow-wrap: anywhere;
            }
            .distribution-calendar__name:hover { text-decoration: underline; }
            .distribution-calendar__person small {
                font-size: .6875rem;
                color: var(--schedule-muted);
            }
            .distribution-calendar__table td { padding: 0; vertical-align: top; }
            .distribution-calendar__day {
                display: flex;
                width: 100%;
                min-height: 3.625rem;
                flex-direction: column;
                justify-content: center;
                gap: .25rem;
                padding: .375rem;
                color: inherit;
                font: inherit;
                cursor: pointer;
            }
            .distribution-calendar__day:hover { background: var(--schedule-hover); }
            .distribution-calendar :is(button, [tabindex]):focus-visible {
                outline: 2px solid var(--schedule-accent);
                outline-offset: -2px;
            }
            .distribution-calendar__hours,
            .distribution-calendar__no-hours {
                display: block;
                width: 100%;
                border-radius: .25rem;
                padding: .2rem .25rem;
                text-align: center;
                white-space: nowrap;
            }
            .distribution-calendar__hours {
                background: var(--schedule-hours);
                color: var(--schedule-accent);
                font-variant-numeric: tabular-nums;
                font-weight: 700;
            }
            .distribution-calendar__hours--override { background: var(--schedule-override); }
            .distribution-calendar__no-hours { color: var(--schedule-muted); }
            .distribution-calendar__empty {
                padding: 1.25rem .75rem;
                text-align: center;
            }
            .distribution-calendar__empty p { margin-top: .25rem; color: var(--schedule-muted); font-size: .875rem; }
            @media (max-width: 640px) {
                .distribution-calendar__table .distribution-calendar__person { width: 8rem; min-width: 8rem; }
            }
        </style>
    @endonce
</x-filament-widgets::widget>
