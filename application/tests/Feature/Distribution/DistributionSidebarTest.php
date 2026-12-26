<?php

namespace Tests\Feature\Distribution;

use App\Filament\Resources\Integrations\DistributionResource;
use App\Models\Integrations\Distribution\Setting;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Livewire;
use Tests\TestCase;

class DistributionSidebarTest extends TestCase
{
    public function test_percentage_fields_are_manual_and_only_count_staff_in_the_current_queue(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE amocrm_staffs (user_id INTEGER, name TEXT, staff_id INTEGER)');
        DB::table('amocrm_staffs')->insert([
            ['staff_id' => 51, 'name' => 'Анна'],
            ['staff_id' => 52, 'name' => 'Борис'],
            ['staff_id' => 53, 'name' => 'Виктор'],
        ]);
        $queue = ['strategy' => 'percentage', 'staffs' => ['52', '51'], 'schedule' => 'schedule_no',
            'check_active' => 'no', 'update_tasks' => 'no', 'update_contact_company' => 'no'];
        $path = 'data.settings.sales.percentages';
        $page = Livewire::test(DistributionSidebarFixture::class)
            ->set('data.settings', ['sales' => $queue, 'support' => ['strategy' => 'rotation'] + $queue])
            ->assertSee('По процентам')
            ->assertSeeHtmlInOrder(['wire:model="'.$path.'.52"', 'wire:model="'.$path.'.51"'])
            ->assertDontSee('wire:model="data.settings.support.percentages.', false)
            ->call('submit')->assertHasErrors([$path]);

        foreach ([[51 => 100], [51 => 40, 52 => 59], [51 => 40, 52 => 61], [51 => -1, 52 => 101],
            [51 => '50.001', 52 => '49.999'], [51 => 40, 52 => 50, 53 => 10]] as $invalid) {
            $page->set($path, $invalid)->call('submit')->assertHasErrors([$path]);
        }
        $page->set($path, [51 => '60,25', 52 => '39.75'])
            ->call('submit')->assertHasNoErrors()
            ->assertSet('saved.settings.0.percentages', [52 => 39.75, 51 => 60.25]);
        $this->assertArrayNotHasKey('percentages', $page->get('saved.settings.1'));
        $page->set('data.settings.sales.staffs', ['51', '53'])
            ->assertDontSee('wire:model="'.$path.'.52"', false)
            ->call('submit')->assertHasErrors([$path])
            ->set($path.'.53', '39.75')->call('submit')->assertHasNoErrors()
            ->assertSet('saved.settings.0.percentages', [51 => 60.25, 53 => 39.75])
            ->set('data.settings.sales.staffs', [])->call('submit')->assertHasErrors(['data.settings.sales.staffs'])
            ->set('data.settings.sales.strategy', 'random')->call('submit')->assertHasNoErrors();
        $this->assertArrayNotHasKey('percentages', $page->get('saved.settings.0'));
    }

    public function test_sidebar_opens_help_and_prices_without_submitting_the_queue(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE amocrm_staffs (user_id INTEGER, name TEXT, staff_id INTEGER)');

        $page = Livewire::test(DistributionSidebarFixture::class)
            ->assertSeeInOrder(['Инструкция', 'Тарифы', 'Оплатить виджет'])
            ->assertDontSee('Видео инструкция')
            ->assertDontSee('2 990')
            ->assertActionHasUrl(
                TestAction::make('support')->schemaComponent('distribution_support', 'form'),
                'https://t.me/cleverplatform_support_bot',
            )
            ->set('data.settings.draft.name', 'Новая очередь')
            ->mountAction(TestAction::make('instruction')->schemaComponent('guide', 'form'))
            ->assertMountedActionModalSee(['Как настроить распределение', 'Распределение Clever'])
            ->assertMountedActionModalDontSee('Вебхук')
            ->unmountAction()
            ->mountAction(TestAction::make('pricing')->schemaComponent('tariffs', 'form'))
            ->assertMountedActionModalSee([
                'Тарифы распределения', '1 месяц', '2 990 руб.', '6 месяцев', '14 900 руб.', '12 месяцев', '24 900 руб.',
            ]);

        $this->assertSame([], $page->instance()->getMountedAction()->getVisibleModalFooterActions());
        $page->unmountAction()->assertSet('data.settings.draft.name', 'Новая очередь');
    }
}

class DistributionSidebarFixture extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public array $data = [];
    public array $saved = [];

    public function submit(): void
    {
        $this->saved = $this->form->getState();
    }

    public function form(Schema $schema): Schema
    {
        return DistributionResource::form($schema->record(new Setting())->statePath('data'));
    }

    public function render(): string
    {
        return '<div>{{ $this->form }} <x-filament-actions::modals /></div>';
    }
}
