<?php

namespace Tests\Feature\Sqns;

use App\Filament\Resources\Integrations\Sqns\Schemas\SqnsForm;
use App\Models\Integrations\Sqns\Setting;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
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

        $this->assertCount(1, $form->getComponents());
    }
}
