<?php

namespace Tests\Feature\Distribution;

use App\Filament\Resources\Integrations\Distribution\ScheduleResource;
use App\Filament\Resources\Integrations\Distribution\ScheduleResource\Widgets\DistributionScheduleCalendar;
use App\Filament\Resources\Integrations\Distribution\TransactionsResource;
use App\Models\amoCRM\Staff;
use App\Models\Integrations\Distribution\Scheduler;
use App\Models\Integrations\Distribution\Setting;
use App\Models\User;
use App\Services\Distribution\ScheduleDayPreview;
use App\Services\Distribution\ScheduleEvaluator;
use App\Services\Distribution\ScheduleSettingsService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleSaveValidationTest extends TestCase
{
    public function test_schedule_save_shows_validation_error_for_overlapping_exceptions(): void
    {
        $user = User::withoutEvents(function (): User {
            return User::query()->create([
                'name' => 'Test User',
                'email' => 'schedule-validation@example.com',
                'password' => 'secret',
            ]);
        });

        Setting::query()->create([
            'user_id' => $user->id,
            'active' => true,
            'settings' => '{}',
        ]);

        $staff = Staff::query()->create([
            'user_id' => $user->id,
            'staff_id' => 101,
            'name' => 'Manager',
            'active' => true,
            'login' => 'manager@example.com',
        ]);

        $payload = app(ScheduleSettingsService::class)->buildPayload([
            'advanced_mode' => false,
            'quick_preset' => 'always',
            'timezone' => 'Europe/Moscow',
            'exceptions' => [
                [
                    'from' => '2026-04-06 10:00:00',
                    'to' => '2026-04-06 12:00:00',
                    'type' => 'work',
                ],
                [
                    'from' => '2026-04-06 11:00:00',
                    'to' => '2026-04-06 13:00:00',
                    'type' => 'free',
                ],
            ],
        ]);

        try {
            app(ScheduleSettingsService::class)->saveForStaff($staff, $payload);
            $this->fail('Validation exception was not thrown.');
        } catch (ValidationException $exception) {
            $errors = collect($exception->errors())->flatten()->all();
        }

        $this->assertContains(
            'Исключения: периоды не должны пересекаться.',
            $errors
        );

        $this->assertSame(0, Scheduler::query()->count());
    }

    public function test_calendar_configure_schedule_action_saves_staff_schedule(): void
    {
        $user = User::withoutEvents(function (): User {
            return User::query()->create([
                'name' => 'Test User',
                'email' => 'schedule-action@example.com',
                'password' => 'secret',
            ]);
        });

        $staff = Staff::query()->create([
            'user_id' => $user->id,
            'staff_id' => 102,
            'name' => 'Manager',
            'active' => true,
            'login' => 'manager-action@example.com',
        ]);

        Setting::query()->create([
            'user_id' => $user->id,
            'active' => true,
            'settings' => json_encode([
                [
                    'queue_uuid' => 'queue-action',
                    'name' => 'Основная',
                    'strategy' => Setting::STRATEGY_ROTATION,
                    'staffs' => [$staff->staff_id],
                ]
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $this->actingAs($user);

        Livewire::test(DistributionScheduleCalendar::class)
            ->callAction('configureSchedule', [
                'staff_id' => $staff->id,
                'advanced_mode' => false,
                'quick_preset' => 'always',
                'timezone' => 'Europe/Moscow',
                'exceptions' => [],
            ])
            ->assertHasNoErrors();

        $this->assertSame(1, Scheduler::query()->count());
        $this->assertSame('always', json_decode(Scheduler::query()->first()->settings, true)['mode']);
    }

    public function test_calendar_hides_free_exceptions_and_splits_work_periods(): void
    {
        $user = User::withoutEvents(function (): User {
            return User::query()->create([
                'name' => 'Test User',
                'email' => 'schedule-free-exception@example.com',
                'password' => 'secret',
            ]);
        });

        $staff = Staff::query()->create([
            'user_id' => $user->id,
            'staff_id' => 103,
            'name' => 'Manager',
            'active' => true,
            'login' => 'manager-free-exception@example.com',
        ]);

        Setting::query()->create([
            'user_id' => $user->id,
            'active' => true,
            'settings' => json_encode([
                [
                    'queue_uuid' => 'queue-free-exception',
                    'name' => 'Основная',
                    'strategy' => Setting::STRATEGY_ROTATION,
                    'staffs' => [$staff->staff_id],
                ]
            ], JSON_UNESCAPED_UNICODE),
        ]);

        app(ScheduleSettingsService::class)->saveForStaff(
            $staff,
            app(ScheduleSettingsService::class)->buildPayload([
                'advanced_mode' => true,
                'mode' => 'weekly',
                'timezone' => 'Europe/Moscow',
                'weekly_rules' => [
                    [
                        'day' => 1,
                        'from' => '08:00:00',
                        'to' => '18:00:00',
                    ],
                ],
                'exceptions' => [
                    [
                        'from' => '2026-04-06 13:00:00',
                        'to' => '2026-04-06 14:00:00',
                        'type' => 'free',
                    ],
                ],
            ]),
            'queue-free-exception',
            0,
        );

        $this->actingAs($user);

        $this->travelTo(Carbon::parse('2026-04-06 12:00:00', 'Europe/Moscow'));

        Livewire::test(DistributionScheduleCalendar::class)
            ->assertSee('08:00 - 13:00')
            ->assertSee('14:00 - 18:00')
            ->assertDontSee('08:00 - 18:00');
    }

    public function test_clicking_a_day_opens_an_editor_before_saving_hours_for_that_date(): void
    {
        [$manager] = $this->createCalendarQueue();
        $arguments = ['staff_id' => $manager->id, 'date' => '2026-04-06'];

        $component = Livewire::test(DistributionScheduleCalendar::class, ['queue' => 'queue-main'])
            ->assertSee('+ Часы')
            ->mountAction('editDay', $arguments)
            ->assertMountedActionModalSee(['6 апреля 2026', 'Задать часы']);

        $this->assertSame(0, Scheduler::query()->count());

        $component->setActionData([
            'day_mode' => 'hours',
            'periods' => [['from' => '09:00', 'to' => '12:00'], ['from' => '15:00', 'to' => '18:00']],
        ])->callMountedAction()->assertHasNoErrors()
            ->assertSee('09:00 - 12:00')
            ->assertSee('15:00 - 18:00');

        $settings = $this->calendarSettings($manager);
        $this->assertSame('weekly', $settings['mode']);
        $this->assertWorking($settings, '2026-04-06 09:00:00');
        $this->assertWorking($settings, '2026-04-06 11:59:59');
        $this->assertWorking($settings, '2026-04-06 12:00:00', false);
        $this->assertWorking($settings, '2026-04-06 15:00:00');
        $this->assertWorking($settings, '2026-04-07 15:00:00', false);

        $component->mountAction('editDay', $arguments)
            ->assertMountedActionModalSee('Рабочие часы')
            ->unmountAction()
            ->assertSee('09:00 - 12:00');
    }

    public function test_editing_or_restoring_a_day_keeps_recurring_rules_and_other_dates(): void
    {
        [$manager] = $this->createCalendarQueue();
        $service = app(ScheduleSettingsService::class);
        $cycle = $service->buildPayload(['quick_preset' => 'cycle_2_2', 'quick_anchor_date' => '2026-04-06']);
        $service->saveForStaff($manager, $cycle, 'queue-main', 0);
        $service->addException($manager, [
            'type' => 'free', 'from' => '2026-04-09 22:00:00', 'to' => '2026-04-11 03:00:00',
        ], 'queue-main', 0);

        $component = Livewire::test(DistributionScheduleCalendar::class, ['queue' => 'queue-main']);
        $component->callAction('editDay', ['day_mode' => 'hours', 'periods' => [['from' => '11:00', 'to' => '16:00']]], [
            'staff_id' => $manager->id, 'date' => '2026-04-06',
        ])->assertHasNoErrors();

        $settings = $this->calendarSettings($manager);
        $this->assertSame($cycle['cycle'], $settings['cycle']);
        $this->assertWorking($settings, '2026-04-06 09:30:00', false);
        $this->assertWorking($settings, '2026-04-06 11:00:00');
        $this->assertWorking($settings, '2026-04-06 16:00:00', false);
        $this->assertWorking($settings, '2026-04-07 09:00:00');

        $arguments = ['staff_id' => $manager->id, 'date' => '2026-04-10'];
        $component->callAction('editDay', ['day_mode' => 'schedule'], $arguments)->assertHasNoErrors();
        $settings = $this->calendarSettings($manager);
        $this->assertWorking($settings, '2026-04-10 09:30:00');
        $this->assertSame([
            ['type' => 'free', 'from' => '2026-04-09 22:00:00', 'to' => '2026-04-09 23:59:59'],
            ['type' => 'free', 'from' => '2026-04-11 00:00:00', 'to' => '2026-04-11 03:00:00'],
        ], array_values(array_filter($settings['exceptions'], fn (array $item): bool => $item['from'] >= '2026-04-09')));

        $component->callAction('editDay', ['day_mode' => 'off'], $arguments)->assertHasNoErrors()
            ->assertSee('Выходной');
        $this->assertWorking($this->calendarSettings($manager), '2026-04-10 09:30:00', false);
    }

    public function test_overlapping_day_hours_do_not_write_a_schedule(): void
    {
        [$manager] = $this->createCalendarQueue();

        Livewire::test(DistributionScheduleCalendar::class, ['queue' => 'queue-main'])
            ->callAction('editDay', [
                'day_mode' => 'hours',
                'periods' => [['from' => '09:00', 'to' => '15:00'], ['from' => '14:00', 'to' => '18:00']],
            ], ['staff_id' => $manager->id, 'date' => '2026-04-06'])
            ->assertHasErrors(['mountedActions.0.data.periods' => 'Периоды работы не должны пересекаться.']);

        $this->assertSame(0, Scheduler::query()->count());
    }

    public function test_hours_until_midnight_do_not_extend_into_the_following_day(): void
    {
        [$manager] = $this->createCalendarQueue();

        Livewire::test(DistributionScheduleCalendar::class, ['queue' => 'queue-main'])
            ->callAction('editDay', [
                'day_mode' => 'hours', 'periods' => [['from' => '21:00', 'to' => '00:00']],
            ], ['staff_id' => $manager->id, 'date' => '2026-04-06'])
            ->assertHasNoErrors()
            ->assertSee('21:00 - 24:00');

        $settings = $this->calendarSettings($manager);
        $this->assertWorking($settings, '2026-04-06 23:59:59');
        $this->assertWorking($settings, '2026-04-07 00:00:00', false);
    }

    public function test_daily_preview_keeps_overnight_hours_and_respects_the_staff_timezone(): void
    {
        $service = app(ScheduleSettingsService::class);
        $preview = new ScheduleDayPreview(json_encode([
            'mode' => 'weekly', 'timezone' => 'Asia/Yekaterinburg',
            'weekly_rules' => [['day' => 1, 'from' => '22:00:00', 'to' => '02:00:00']],
        ]), $service);

        $this->assertSame('Asia/Yekaterinburg', $preview->timezone);
        $this->assertSame([['from' => '22:00', 'to' => '00:00']], $preview->forDate('2026-04-06')['periods']);
        $this->assertSame([['from' => '00:00', 'to' => '02:00']], $preview->forDate('2026-04-07')['periods']);
    }

    public function test_bulk_cycle_applies_only_to_selected_staff_in_the_current_queue(): void
    {
        [$manager, $colleague, $unselected] = $this->createCalendarQueue();
        $service = app(ScheduleSettingsService::class);
        $exception = ['type' => 'free', 'from' => '2026-04-07 00:00:00', 'to' => '2026-04-07 23:59:59'];
        $service->addException($manager, $exception, 'queue-main', 0);
        $otherQueue = $service->buildPayload(['quick_preset' => 'always']);
        $service->saveForStaff($manager, $otherQueue, 'queue-other', 1);

        Livewire::test(DistributionScheduleCalendar::class, ['queue' => 'queue-main'])
            ->assertSee('Настроить 2/2')
            ->callAction('applyCycle', [
                'staff_ids' => [$manager->id, $colleague->id],
                'quick_anchor_date' => '2026-04-06',
                'timezone' => 'Asia/Yekaterinburg',
                'quick_from' => '09:00',
                'quick_to' => '18:00',
            ])->assertHasNoErrors();

        $managerSettings = $this->calendarSettings($manager);
        $colleagueSettings = $this->calendarSettings($colleague);
        $this->assertSame('Asia/Yekaterinburg', $managerSettings['timezone']);
        $this->assertSame('Asia/Yekaterinburg', $colleagueSettings['timezone']);
        $this->assertSame([
            'anchor_date' => '2026-04-06', 'from' => '09:00:00', 'to' => '18:00:00', 'work_days' => 2, 'rest_days' => 2,
        ], $managerSettings['cycle']);
        $this->assertSame($managerSettings['cycle'], $colleagueSettings['cycle']);
        $this->assertSame([$exception], $managerSettings['exceptions']);
        $this->assertSame([], $colleagueSettings['exceptions']);
        $this->assertSame([], $this->calendarSettings($unselected));
        $this->assertSame($otherQueue, $this->calendarSettings($manager, 'queue-other'));
    }

    public function test_bulk_weekdays_sets_monday_to_friday_without_an_anchor_date_and_keeps_day_edits(): void
    {
        [$manager, $colleague, $unselected] = $this->createCalendarQueue();
        $service = app(ScheduleSettingsService::class);
        $service->replaceDayHours($manager, '2026-04-07', [], 'queue-main', 0);
        $otherQueue = $service->buildPayload(['quick_preset' => 'always']);
        $service->saveForStaff($manager, $otherQueue, 'queue-other', 1);

        Livewire::test(DistributionScheduleCalendar::class, ['queue' => 'queue-main'])
            ->assertSee('Настроить 5/2')
            ->mountAction('applyWeekdays')
            ->assertMountedActionModalSee('с понедельника по пятницу')
            ->assertMountedActionModalDontSee('Первый рабочий день')
            ->setActionData([
                'staff_ids' => [$manager->id, $colleague->id],
                'timezone' => 'Asia/Yekaterinburg',
                'quick_from' => '10:00',
                'quick_to' => '19:00',
            ])->callMountedAction()->assertHasNoErrors()
            ->assertSee('10:00 - 19:00');

        $managerSettings = $this->calendarSettings($manager);
        $colleagueSettings = $this->calendarSettings($colleague);
        $this->assertSame('weekly', $colleagueSettings['mode']);
        $this->assertSame('Asia/Yekaterinburg', $colleagueSettings['timezone']);
        $this->assertSame([1, 2, 3, 4, 5], array_column($colleagueSettings['weekly_rules'], 'day'));
        $this->assertSame($colleagueSettings['weekly_rules'], $managerSettings['weekly_rules']);
        $this->assertWorking($managerSettings, '2026-04-07 12:00:00', false);
        $this->assertWorking($colleagueSettings, '2026-04-07 12:00:00');
        $this->assertWorking($colleagueSettings, '2026-04-10 18:59:59');
        $this->assertWorking($colleagueSettings, '2026-04-11 12:00:00', false);
        $this->assertWorking($colleagueSettings, '2026-04-12 12:00:00', false);
        $this->assertWorking($colleagueSettings, '2026-04-13 10:00:00');
        $this->assertSame([], $this->calendarSettings($unselected));
        $this->assertSame($otherQueue, $this->calendarSettings($manager, 'queue-other'));
    }

    public function test_bulk_cycle_rejects_an_employee_outside_the_queue_without_partial_save(): void
    {
        [$manager, , , $outsider] = $this->createCalendarQueue();

        Livewire::test(DistributionScheduleCalendar::class, ['queue' => 'queue-main'])
            ->callAction('applyCycle', [
                'staff_ids' => [$manager->id, $outsider->id],
                'quick_anchor_date' => '2026-04-06',
                'timezone' => 'Europe/Moscow',
                'quick_from' => '09:00',
                'quick_to' => '18:00',
            ])->assertHasErrors();

        $this->assertSame(0, Scheduler::query()->count());
    }

    public function test_calendar_switches_to_month_and_changes_period(): void
    {
        $this->createCalendarQueue();

        Livewire::test(DistributionScheduleCalendar::class, ['queue' => 'queue-main'])
            ->assertSee('06.04 - 12.04.2026')
            ->call('setCalendarView', 'month')
            ->assertSee('апрель 2026')
            ->assertSeeHtml('datetime="2026-04-30"')
            ->call('movePeriod', 1)
            ->assertSee('май 2026')
            ->assertSeeHtml('datetime="2026-05-31"')
            ->call('goToToday')
            ->assertSee('06.04 - 12.04.2026');
    }

    public function test_schedule_page_loads_the_calendar_for_the_requested_queue(): void
    {
        $this->createCalendarQueue();
        (require database_path('migrations/2023_08_23_115216_create_notifications_table.php'))->up();

        $this->get(ScheduleResource::getUrl('index', ['queue' => 'queue-other']))
            ->assertOk()
            ->assertSee('История')
            ->assertSee('href="' . TransactionsResource::getUrl() . '"', false)
            ->assertSee('График очереди: Другая')
            ->assertSee('Outsider')
            ->assertDontSee('Colleague')
            ->assertSee('Настроить 2/2')
            ->assertSee('Настроить 5/2');
    }

    /** @return array{Staff, Staff, Staff, Staff} */
    private function createCalendarQueue(): array
    {
        $this->travelTo(Carbon::parse('2026-04-06 12:00:00', 'Europe/Moscow'));
        $user = User::withoutEvents(fn (): User => User::query()->create([
            'name' => 'Test User', 'email' => 'calendar-actions@example.com', 'password' => 'secret', 'active' => true,
        ]));

        $staffs = [];
        foreach (['Manager', 'Colleague', 'Unselected', 'Outsider'] as $index => $name) {
            $staffs[] = Staff::query()->create([
                'user_id' => $user->id, 'staff_id' => 200 + $index, 'name' => $name, 'active' => true,
            ]);
        }

        Setting::query()->create([
            'user_id' => $user->id, 'active' => true, 'settings' => json_encode([
                ['queue_uuid' => 'queue-main', 'name' => 'Основная', 'staffs' => [200, 201, 202]],
                ['queue_uuid' => 'queue-other', 'name' => 'Другая', 'staffs' => [200, 203]],
            ]),
        ]);

        $this->actingAs($user);

        return $staffs;
    }

    private function calendarSettings(Staff $staff, string $queue = 'queue-main'): array
    {
        $service = app(ScheduleSettingsService::class);

        return $service->decodeSettings($service->settingsForStaff($staff, $queue));
    }

    private function assertWorking(array $settings, string $time, bool $expected = true): void
    {
        $timezone = $settings['timezone'];

        $this->assertSame($expected, ScheduleEvaluator::isWorkingNow(json_encode($settings), Carbon::parse($time, $timezone), $timezone), $time);
    }

    public function test_schedule_service_removes_matching_exception(): void
    {
        $user = User::withoutEvents(function (): User {
            return User::query()->create([
                'name' => 'Test User',
                'email' => 'schedule-remove-exception@example.com',
                'password' => 'secret',
            ]);
        });

        $staff = Staff::query()->create([
            'user_id' => $user->id,
            'staff_id' => 104,
            'name' => 'Manager',
            'active' => true,
            'login' => 'manager-remove-exception@example.com',
        ]);

        $service = app(ScheduleSettingsService::class);
        $service->addException($staff, [
            'type' => 'work',
            'from' => '2026-04-06 10:00:00',
            'to' => '2026-04-06 12:00:00',
        ]);

        $this->assertTrue(
            $service->removeException(
                $staff,
                'work',
                '2026-04-06 10:00:00',
                '2026-04-06 12:00:00',
            )
        );

        $settings = json_decode(Scheduler::query()->first()->settings, true);

        $this->assertSame([], $settings['exceptions']);
    }

    public function test_schedule_service_merges_overlapping_work_periods(): void
    {
        $user = User::withoutEvents(function (): User {
            return User::query()->create([
                'name' => 'Test User',
                'email' => 'schedule-merge-work-periods@example.com',
                'password' => 'secret',
            ]);
        });

        $staff = Staff::query()->create([
            'user_id' => $user->id,
            'staff_id' => 107,
            'name' => 'Manager',
            'active' => true,
            'login' => 'manager-merge-work-periods@example.com',
        ]);

        $service = app(ScheduleSettingsService::class);
        $service->addException($staff, [
            'type' => 'work',
            'from' => '2026-04-06 10:00:00',
            'to' => '2026-04-06 12:00:00',
        ]);
        $service->addException($staff, [
            'type' => 'work',
            'from' => '2026-04-06 11:00:00',
            'to' => '2026-04-06 14:00:00',
        ]);

        $settings = json_decode(Scheduler::query()->first()->settings, true);

        $this->assertSame([
            [
                'type' => 'work',
                'from' => '2026-04-06 10:00:00',
                'to' => '2026-04-06 14:00:00',
            ],
        ], $settings['exceptions']);
    }

    public function test_schedule_service_cuts_hidden_free_periods_when_work_period_is_added(): void
    {
        $user = User::withoutEvents(function (): User {
            return User::query()->create([
                'name' => 'Test User',
                'email' => 'schedule-cut-free-periods@example.com',
                'password' => 'secret',
            ]);
        });

        $staff = Staff::query()->create([
            'user_id' => $user->id,
            'staff_id' => 108,
            'name' => 'Manager',
            'active' => true,
            'login' => 'manager-cut-free-periods@example.com',
        ]);

        $service = app(ScheduleSettingsService::class);
        $service->addException($staff, [
            'type' => 'free',
            'from' => '2026-04-06 09:00:00',
            'to' => '2026-04-06 17:00:00',
        ]);
        $service->addException($staff, [
            'type' => 'work',
            'from' => '2026-04-06 11:00:00',
            'to' => '2026-04-06 14:00:00',
        ]);

        $settings = json_decode(Scheduler::query()->first()->settings, true);

        $this->assertSame([
            [
                'type' => 'free',
                'from' => '2026-04-06 09:00:00',
                'to' => '2026-04-06 11:00:00',
            ],
            [
                'type' => 'work',
                'from' => '2026-04-06 11:00:00',
                'to' => '2026-04-06 14:00:00',
            ],
            [
                'type' => 'free',
                'from' => '2026-04-06 14:00:00',
                'to' => '2026-04-06 17:00:00',
            ],
        ], $settings['exceptions']);
    }

    public function test_schedule_service_replaces_matching_exception(): void
    {
        $user = User::withoutEvents(function (): User {
            return User::query()->create([
                'name' => 'Test User',
                'email' => 'schedule-replace-exception@example.com',
                'password' => 'secret',
            ]);
        });

        $staff = Staff::query()->create([
            'user_id' => $user->id,
            'staff_id' => 105,
            'name' => 'Manager',
            'active' => true,
            'login' => 'manager-replace-exception@example.com',
        ]);

        $service = app(ScheduleSettingsService::class);
        $service->addException($staff, [
            'type' => 'work',
            'from' => '2026-04-06 10:00:00',
            'to' => '2026-04-06 12:00:00',
        ]);

        $this->assertTrue(
            $service->replaceException(
                $staff,
                'work',
                '2026-04-06 10:00:00',
                '2026-04-06 12:00:00',
                '2026-04-06 11:00:00',
                '2026-04-06 13:30:00',
            )
        );

        $settings = json_decode(Scheduler::query()->first()->settings, true);

        $this->assertSame([
            [
                'type' => 'work',
                'from' => '2026-04-06 11:00:00',
                'to' => '2026-04-06 13:30:00',
            ]
        ], $settings['exceptions']);
    }

    public function test_schedule_service_keeps_separate_queue_schedules_for_same_staff(): void
    {
        $user = User::withoutEvents(function (): User {
            return User::query()->create([
                'name' => 'Test User',
                'email' => 'schedule-queue-scope@example.com',
                'password' => 'secret',
            ]);
        });

        $staff = Staff::query()->create([
            'user_id' => $user->id,
            'staff_id' => 106,
            'name' => 'Manager',
            'active' => true,
            'login' => 'manager-queue-scope@example.com',
        ]);

        $service = app(ScheduleSettingsService::class);
        $service->saveForStaff($staff, [
            'mode' => 'always',
            'timezone' => 'UTC',
            'exceptions' => [],
        ], 'queue-a', 0);
        $service->saveForStaff($staff, [
            'mode' => 'weekly',
            'timezone' => 'UTC',
            'weekly_rules' => [
                [
                    'day' => 1,
                    'from' => '09:00:00',
                    'to' => '18:00:00',
                ]
            ],
            'exceptions' => [],
        ], 'queue-b', 1);

        $this->assertSame(2, Scheduler::query()->count());
        $this->assertSame(
            'always',
            json_decode($service->settingsForStaff($staff, 'queue-a', 0), true)['mode']
        );
        $this->assertSame(
            'weekly',
            json_decode($service->settingsForStaff($staff, 'queue-b', 1), true)['mode']
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('uuid')->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('is_root')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('distribution_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->longText('settings')->nullable();
            $table->longText('cursors')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('user_id');
            $table->timestamps();
        });

        Schema::create('amocrm_staffs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('name')->nullable();
            $table->integer('staff_id')->nullable();
            $table->integer('group_id')->nullable();
            $table->string('group_name')->nullable();
            $table->boolean('active')->default(true);
            $table->string('login')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('admin')->default(false);
            $table->timestamps();
        });

        Schema::create('distribution_schedulers', function (Blueprint $table) {
            $table->increments('id');
            $table->longText('settings')->nullable();
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('staff_id');
            $table->string('queue_uuid', 36)->nullable();
            $table->integer('template')->nullable();
            $table->timestamps();
        });

        Filament::setCurrentPanel('app');
        Filament::setServingStatus();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        Schema::dropIfExists('distribution_schedulers');
        Schema::dropIfExists('amocrm_staffs');
        Schema::dropIfExists('distribution_settings');
        Schema::dropIfExists('users');

        parent::tearDown();
    }
}
