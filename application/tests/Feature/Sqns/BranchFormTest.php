<?php

namespace Tests\Feature\Sqns;

use App\Filament\Resources\Integrations\Sqns\Schemas\SqnsForm;
use App\Jobs\Sqns\SyncVisits;
use App\Models\Integrations\Sqns\Setting;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Component;
use Livewire\Livewire;
use Tests\TestCase;

class BranchFormTest extends TestCase
{
    public function test_branch_form_shows_all_routing_fields_with_shared_defaults_and_field_mapping(): void
    {
        config([
            'database.default' => 'sqns_branch_form_test',
            'database.connections.sqns_branch_form_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        $connection = DB::connection();
        $connection->getSchemaBuilder()->create('amocrm_statuses', function (Blueprint $table): void {
            $table->id();
            $table->integer('user_id');
            $table->integer('pipeline_id');
            $table->string('pipeline_name');
            $table->integer('status_id');
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->boolean('is_archive')->default(false);
        });

        $connection->table('amocrm_statuses')->insert([
            ['user_id' => 1, 'pipeline_id' => 100, 'pipeline_name' => 'Common', 'status_id' => 204, 'name' => 'Booked'],
            ['user_id' => 1, 'pipeline_id' => 101, 'pipeline_name' => 'Branch A', 'status_id' => 205, 'name' => 'Booked A'],
            ['user_id' => 1, 'pipeline_id' => 102, 'pipeline_name' => 'Branch B', 'status_id' => 206, 'name' => 'Booked B'],
        ]);

        $livewire = new class extends Component implements HasSchemas
        {
            use InteractsWithSchemas;

            public ?array $data = [];
        };

        $form = SqnsForm::configure(Schema::make($livewire)
            ->statePath('data')
            ->model(new Setting(['user_id' => 1])))
            ->fill([
                'pipelines' => [100],
                'status_id_wait' => '100.204',
                'branch_settings' => [[], ['pipelines' => [101, 102]]],
            ]);

        $repeater = $form->getComponentByStatePath('branch_settings');
        $this->assertInstanceOf(Repeater::class, $repeater);
        [$inherits, $overrides] = array_values($repeater->getChildSchemas());

        foreach (['pipelines', 'default_responsible_user_id', ...array_keys(Setting::STATUS_MAPPING_FIELDS)] as $field) {
            $common = $form->getComponentByStatePath($field);
            $this->assertInstanceOf(Select::class, $common);

            foreach ([$inherits, $overrides] as $branch) {
                $select = $branch->getComponentByStatePath($field);
                $this->assertInstanceOf(Select::class, $select);
                $this->assertTrue($select->isVisible());
                $this->assertSame($common->getLabel(), $select->getLabel());
            }
        }

        $inheritedStatus = $inherits->getComponentByStatePath('status_id_wait');
        $this->assertSame(['Common' => ['100.204' => 'Booked']], $inheritedStatus->getOptions());
        $this->assertFalse($inheritedStatus->isRequired());
        $this->assertSame('Как в общих настройках', $inheritedStatus->getPlaceholder());

        $overrideStatus = $overrides->getComponentByStatePath('status_id_wait');
        $this->assertSame([
            'Branch A' => ['101.205' => 'Booked A'],
            'Branch B' => ['102.206' => 'Booked B'],
        ], $overrideStatus->getOptions());
        $this->assertTrue($overrideStatus->isRequired());
        $this->assertSame('Выберите этап', $overrideStatus->getPlaceholder());

        foreach (['fields_lead', 'fields_contact'] as $field) {
            $this->assertInstanceOf(Repeater::class, $form->getComponentByStatePath($field));
            $this->assertNull($inherits->getComponentByStatePath($field));
            $this->assertNull($overrides->getComponentByStatePath($field));
        }

        $this->assertCount(2, $form->getComponents());
        $leftColumn = $form->getComponents()[0]->getChildSchema();
        [$connectionSettings, $commonSettings, $branches, $mapping] = $leftColumn->getComponents();
        $this->assertInstanceOf(Section::class, $connectionSettings);
        $this->assertFalse($connectionSettings->isCollapsible());
        $this->assertInstanceOf(Section::class, $commonSettings);
        $this->assertNull($commonSettings->getHeading());
        $this->assertTrue($commonSettings->isCollapsible());
        $this->assertFalse($commonSettings->isCollapsed());
        $this->assertSame($repeater, $branches);
        $this->assertTrue($repeater->isLabelHidden());
        $this->assertTrue($repeater->isCollapsible());
        $this->assertTrue($repeater->isCollapsed($overrides));
        $this->assertInstanceOf(Section::class, $mapping);
        $this->assertSame($form->getComponentByStatePath('fields_lead'), $mapping->getChildSchema()->getComponentByStatePath('fields_lead'));
        $this->assertSame($form->getComponentByStatePath('fields_contact'), $mapping->getChildSchema()->getComponentByStatePath('fields_contact'));
    }

    public function test_adding_branches_creates_separate_cards_below_common_settings(): void
    {
        $add = TestAction::make('add')->schemaComponent('branch_settings', 'form');
        $page = Livewire::test(SqnsSidebarFixture::class)
            ->assertDontSee('Общие настройки')
            ->assertSeeInOrder(['Воронки SQNS', 'Добавить филиал', 'Настройка полей amoCRM'])
            ->set('data.status_id_wait', '100.204')
            ->callAction($add);

        $firstBranch = array_key_first($page->get('data.branch_settings'));
        $this->assertNotNull($firstBranch);
        $branchHtml = $page->effects['partials']['schema-component::form.branch_settings'] ?? $page->html();
        $this->assertStringContainsString('Новый филиал', $branchHtml);
        $this->assertStringContainsString('\u0022isCollapsed\u0022:false', $branchHtml);

        $page->set('data.branch_settings.'.$firstBranch.'.status_id_wait', '100.207')
            ->callAction($add)
            ->assertSet('data.status_id_wait', '100.204')
            ->assertSet('data.branch_settings.'.$firstBranch.'.status_id_wait', '100.207');

        $branches = $page->get('data.branch_settings');
        $this->assertCount(2, $branches);
        $this->assertNull($branches[array_key_last($branches)]['status_id_wait']);
    }

    public function test_invoice_form_shows_the_total_for_two_branches(): void
    {
        $invoice = TestAction::make('request_invoice')->schemaComponent('sqns_invoice', 'form');
        $page = Livewire::test(SqnsSidebarFixture::class)
            ->mountAction($invoice)
            ->assertActionMounted($invoice)
            ->set('mountedActions.0.data.quantity', 2);

        $rendered = implode('', $page->effects['partials'] ?? []).$page->html();
        $this->assertTrue(str_contains($rendered, '15 980 руб'), 'The invoice form should show twice the price of one branch.');
    }

    public function test_sidebar_keeps_instructions_disabled_and_supports_tariffs_and_visit_sync(): void
    {
        Queue::fake();
        $page = Livewire::test(SqnsSidebarFixture::class);
        $pricing = TestAction::make('pricing')->schemaComponent('tariffs', 'form');
        $instruction = TestAction::make('instruction')->schemaComponent('guide', 'form');
        $sync = TestAction::make('sync_visits')->schemaComponent('visits', 'form');

        $page->assertActionDisabled($sync)
            ->assertDontSee('7 990 руб')
            ->mountAction($pricing)
            ->assertActionMounted($pricing);

        $tariffs = $page->effects['partials']['action-modals'] ?? $page->html();
        foreach (['Тарифы SQNS', '3 месяца', '6 месяцев', '12 месяцев', '24 месяца', '7 990 руб', '39 900 руб'] as $label) {
            $this->assertStringContainsString($label, $tariffs);
        }
        $this->assertStringNotContainsString('2 990 руб', $tariffs);
        $this->assertStringNotContainsString('1 месяц', $tariffs);
        $this->assertStringContainsString('sqns-pricing-modal', $tariffs);
        $this->assertStringContainsString('fi-width-lg', $tariffs);
        $this->assertSame(4, substr_count($tariffs, 'class="sqns-pricing__plan"'));
        $this->assertSame([], $page->instance()->getMountedAction()->getVisibleModalFooterActions());

        $page->unmountAction()
            ->assertActionVisible($instruction)
            ->assertActionDisabled($instruction)
            ->mountAction($instruction)
            ->assertActionNotMounted($instruction)
            ->set('connected', true)
            ->callAction($sync, ['date_from' => '2026-12-01', 'date_till' => '2026-12-12'])
            ->assertHasNoActionErrors();

        Queue::assertPushed(SyncVisits::class, fn (SyncVisits $job): bool => $job->settingId === 57
            && $job->dateFrom === '2026-12-01'
            && $job->dateTill === '2026-12-12');
    }
}

class SqnsSidebarFixture extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public ?array $data = [];

    public bool $connected = false;

    public function form(Schema $schema): Schema
    {
        $setting = (new Setting)->forceFill([
            'id' => 57,
            'token' => $this->connected ? 'test-token' : null,
            ...array_fill_keys(array_keys(Setting::STATUS_MAPPING_FIELDS), '100.204'),
        ]);

        return SqnsForm::configure($schema->record($setting)->statePath('data'));
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->form }}
                <x-filament-actions::modals />
            </div>
            BLADE;
    }
}
