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

    public function form(Schema $schema): Schema
    {
        return DistributionResource::form($schema->record(new Setting())->statePath('data'));
    }

    public function render(): string
    {
        return '<div>{{ $this->form }} <x-filament-actions::modals /></div>';
    }
}
