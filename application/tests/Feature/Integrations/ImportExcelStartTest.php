<?php

namespace Tests\Feature\Integrations;

use App\Filament\Resources\Integrations\ImportExcel\ImportResource;
use App\Filament\Resources\Integrations\ImportExcel\ImportResource\Pages\EditImport;
use App\Filament\Resources\Integrations\ImportExcel\ImportResource\Pages\ListImport;
use App\Jobs\ImportExcel\ParseImportFile;
use App\Jobs\ImportExcel\ProcessImportRow;
use App\Models\Integrations\ImportExcel\ImportRecord;
use App\Models\Integrations\ImportExcel\ImportSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ImportExcelStartTest extends TestCase
{
    private ImportSetting $setting;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'import_test',
            'database.connections.import_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'queue.default' => 'sync',
            'cache.default' => 'array',
            'services.amocrm.widgets.import-excel.client_id' => 'excel-test',
            'services.amocrm.widgets.import-excel.client_secret' => 'test-secret',
        ]);
        DB::purge('import_test');
        Http::preventStrayRequests();
        Storage::fake('exports');
        Queue::fake([ProcessImportRow::class]);

        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, active INTEGER)');
        DB::statement('CREATE TABLE accounts (id INTEGER PRIMARY KEY, user_id INTEGER, widget TEXT,
            active INTEGER, client_id TEXT, client_secret TEXT, subdomain TEXT)');
        DB::statement('CREATE TABLE apps (id INTEGER PRIMARY KEY, user_id INTEGER, setting_id INTEGER,
            resource_name TEXT, name TEXT, status INTEGER)');
        DB::statement('CREATE TABLE amocrm_staffs (user_id INTEGER, active INTEGER, staff_id INTEGER, name TEXT)');
        DB::statement('CREATE TABLE amocrm_fields (user_id INTEGER, active INTEGER, field_id INTEGER, name TEXT, entity_type TEXT)');
        DB::statement('CREATE TABLE amocrm_statuses (id INTEGER, user_id INTEGER, active INTEGER, name TEXT, is_archive INTEGER, pipeline_name TEXT)');
        foreach ([
            '2026_02_06_100000_create_amocrm_import_settings_table',
            '2026_02_06_110000_create_amocrm_import_records_table',
            '2026_02_06_160000_add_fields_columns_to_import_settings_table',
            '2026_02_06_170000_add_file_path_to_import_records_table',
            '2026_02_06_190000_add_name_fields_to_import_settings_table',
            '2026_02_06_200000_add_webhook_column_ex_settings_table',
            '2026_08_02_141500_add_responsible_user_column_to_import_settings_table',
            '2026_08_09_120000_add_lead_tag_column_to_import_settings_table',
            '2026_08_09_121000_add_lead_note_column_to_import_settings_table',
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }

        DB::table('users')->insert(['id' => 1, 'active' => 1]);
        DB::table('accounts')->insert(['id' => 9, 'user_id' => 1, 'widget' => 'import-excel',
            'active' => 1, 'client_id' => 'excel-test', 'client_secret' => 'test-secret', 'subdomain' => 'test']);
        $this->setting = ImportSetting::create(['user_id' => 1, 'active' => true, 'file_path' => 'clients.csv']);
        DB::table('apps')->insert(['user_id' => 1, 'setting_id' => $this->setting->id,
            'resource_name' => ImportResource::class, 'name' => 'import-excel', 'status' => 1]);
        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    public function test_start_import_saves_the_current_file_and_sends_it_without_a_history_action(): void
    {
        Storage::disk('exports')->put('clients.csv', "Имя,Телефон\nСтарый,1\n");
        $file = UploadedFile::fake()->createWithContent('clients.csv', "Имя,Телефон\nНовый,2\n");
        Livewire::test(EditImport::class, ['record' => $this->setting->id])
            ->set('data.file_path', [])
            ->set('data.file_path', [$file])
            ->set('data.contact_name', 'Имя')
            ->callAction('import')
            ->assertHasNoErrors()
            ->assertRedirect(ImportResource::getUrl('list'));

        $this->assertSame('Имя', $this->setting->refresh()->contact_name);
        $this->assertNotSame('clients.csv', $this->setting->file_path);
        $this->assertSame("Имя,Телефон\nСтарый,1\n", Storage::disk('exports')->get('clients.csv'));
        $record = ImportRecord::sole();
        $this->assertSame('clients', $record->filename);
        $this->assertSame('Новый', $record->row_data['Имя']);
        Queue::assertPushedOn('import_excel', ProcessImportRow::class, fn ($job) => $job->recordId === $record->id);
        Livewire::test(ListImport::class)
            ->assertActionDoesNotExist('import_all')
            ->assertDontSee('Выгрузить все')
            ->assertActionExists('settings')
            ->assertActionExists('cancel_all');
        Queue::assertPushed(ProcessImportRow::class, 1);
    }

    public function test_only_new_nonempty_rows_across_chunks_are_dispatched_once(): void
    {
        foreach (['processing', 'failed', 'completed'] as $status) {
            $this->setting->records()->create(['user_id' => 1, 'filename' => 'clients',
                'status' => $status, 'row_data' => ['Имя' => 'Старый']]);
        }
        $previous = ImportRecord::all()->keyBy('id');
        Storage::disk('exports')->put('clients.csv', "Имя,Сумма\n,\n,0\n".str_repeat("Новый,42\n", 201));

        (new ParseImportFile($this->setting->id, 'clients.csv'))->handle();

        $new = ImportRecord::whereNotIn('id', $previous->keys())->orderBy('id')->get();
        $this->assertCount(202, $new);
        $this->assertSame('0', (string) $new->first()->row_data['Сумма']);
        $jobs = Queue::pushed(ProcessImportRow::class);
        $this->assertEqualsCanonicalizing($new->modelKeys(), $jobs->pluck('recordId')->all());
        $this->assertTrue($jobs->every(fn ($job) => $job->queue === 'import_excel'
            && $job->settingId === $this->setting->id && $job->account?->id === 9));
        $this->assertEquals($previous->toArray(), ImportRecord::findMany($previous->keys())->keyBy('id')->toArray());
    }

    public function test_saving_alone_does_not_send_and_history_retries_only_selected_rows(): void
    {
        Storage::disk('exports')->put('clients.csv', "Имя,Телефон\nНовый,2\n");
        Livewire::test(EditImport::class, ['record' => $this->setting->id])
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(0, ImportRecord::count());
        Queue::assertNotPushed(ProcessImportRow::class);

        $data = ['user_id' => 1, 'filename' => 'clients', 'row_data' => ['Имя' => 'Старый']];
        $selected = $this->setting->records()->create($data + ['status' => 'failed']);
        $completed = $this->setting->records()->create($data + ['status' => 'completed']);
        $this->setting->records()->create($data + ['status' => 'processing']);
        Livewire::test(ListImport::class)
            ->callTableBulkAction('run_export', [$selected, $completed])
            ->assertHasNoErrors();

        $this->assertSame([$selected->id], Queue::pushed(ProcessImportRow::class)->pluck('recordId')->all());
    }

    public function test_replaced_missing_and_inactive_files_are_not_sent(): void
    {
        $job = new ParseImportFile($this->setting->id, 'clients.csv');
        $job->handle();
        Storage::disk('exports')->put('other.csv', "Имя,Сумма\nДругой,2\n");
        $this->setting->update(['file_path' => 'other.csv']);
        $job->handle();
        $this->setting->update(['active' => false]);
        $other = new ParseImportFile($this->setting->id, 'other.csv');
        $this->assertNotSame($job->uniqueId(), $other->uniqueId());
        $other->handle();

        Queue::assertNotPushed(ProcessImportRow::class);
        $this->assertSame(0, ImportRecord::count());
    }

    public function test_failure_in_a_later_chunk_rolls_back_the_whole_file_before_dispatch(): void
    {
        DB::statement("CREATE TRIGGER reject_next_chunk BEFORE INSERT ON import_records
            WHEN (SELECT COUNT(*) FROM import_records) >= 200 BEGIN SELECT RAISE(ABORT, 'chunk failed'); END");
        Storage::disk('exports')->put('clients.csv', "Имя,Сумма\n".str_repeat("Новый,42\n", 201));

        try {
            (new ParseImportFile($this->setting->id, 'clients.csv'))->handle();
            $this->fail('Expected the second insert to fail');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('chunk failed', $exception->getMessage());
        }

        Queue::assertNotPushed(ProcessImportRow::class);
        $this->assertSame(0, ImportRecord::count());
    }
}
