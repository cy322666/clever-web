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
use App\Services\amoCRM\Client;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use Ufee\Amo\Models\Company;
use Ufee\Amo\Models\Contact;
use Ufee\Amo\Models\Lead;
use Ufee\Amo\Models\Note;
use Ufee\Amo\Oauthapi;
use Ufee\Amo\Services\Companies;
use Ufee\Amo\Services\Contacts;
use Ufee\Amo\Services\Leads;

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

    public function test_failed_tag_or_note_save_reuses_the_lead_and_does_not_duplicate_the_note(): void
    {
        $this->setting->update([
            'lead_name' => 'Название',
            'lead_note_column' => 'Заметка',
            'lead_tag_column' => 'Теги',
            'tag' => 'Общий, Новые',
            'default_status_id' => '12.34',
            'default_sale' => 'Бюджет',
        ]);
        $record = $this->setting->records()->create([
            'user_id' => 1,
            'row_data' => [
                'Название' => 'Тест', 'Заметка' => 'Текст', 'Теги' => 'Новые, VIP, , VIP', 'Бюджет' => '0',
            ],
        ]);
        $lead = $this->createMock(Lead::class);
        $lead->method('__get')->willReturnMap([['id', 44]]);
        $lead->expects($this->exactly(3))->method('attachTags')->with(['Общий', 'Новые', 'VIP']);
        $lead->expects($this->exactly(4))->method('save')->willReturnOnConsecutiveCalls(true, false, true, true);
        $note = $this->createMock(Note::class);
        $lead->expects($this->once())->method('createNote')->with(4)->willReturn($note);
        $note->expects($this->once())->method('__set')->with('text', 'Текст');
        $note->expects($this->once())->method('save')->willReturn(false);

        $leads = $this->createMock(Leads::class);
        $leads->expects($this->once())->method('create')->willReturn($lead);
        $leads->expects($this->exactly(2))->method('find')->with(44)->willReturn($lead);
        $client = $this->createMock(Client::class);
        $client->service = $this->createMock(Oauthapi::class);
        $client->service->method('__call')->with('leads', [])->willReturn($leads);
        $client->expects($this->exactly(2))->method('requestV4')->with('GET', '/api/v4/leads/44/notes')
            ->willReturnOnConsecutiveCalls([], ['_embedded' => ['notes' => [['params' => ['text' => 'Текст']]]]]);
        $this->app->bind(Client::class, fn () => $client);

        $job = new ProcessImportRow($this->setting->id, $record->id);
        $job->handle();
        $this->assertSame(ImportRecord::STATUS_FAILED, $record->refresh()->status);
        $this->assertStringContainsString('тегов', $record->error_message);
        $this->assertSame(44, $record->lead_id);

        $job->handle();
        $this->assertSame(ImportRecord::STATUS_FAILED, $record->refresh()->status);
        $this->assertStringContainsString('примечания', $record->error_message);

        $job->handle();
        $this->assertSame(ImportRecord::STATUS_COMPLETED, $record->refresh()->status);
        $this->assertNull($record->error_message);
        $this->assertSame(44, $record->lead_id);
    }

    public function test_failed_company_link_keeps_all_ids_and_retries_without_creating_duplicates(): void
    {
        $this->setting->update([
            'contact_name' => 'Имя', 'company_name' => 'Компания', 'lead_name' => 'Название',
            'default_status_id' => '12.34', 'tag' => 'Импорт',
        ]);
        $record = $this->setting->records()->create([
            'user_id' => 1, 'row_data' => ['Имя' => 'Иван', 'Компания' => 'ООО', 'Название' => 'Тест'],
        ]);

        $contact = $this->createMock(Contact::class);
        $contact->method('__get')->willReturnMap([['id', 11]]);
        $contact->method('save')->willReturn(true);
        $contact->expects($this->exactly(2))->method('attachTags')->with(['Импорт']);
        $lead = $this->createMock(Lead::class);
        $lead->method('__get')->willReturnMap([['id', 22]]);
        $contact->expects($this->once())->method('createLead')->willReturn($lead);
        $lead->expects($this->exactly(2))->method('attachCompany')->with(33);
        $lead->method('save')->willReturnOnConsecutiveCalls(true, true, false, true, true);
        $company = $this->createMock(Company::class);
        $company->method('__get')->willReturnMap([['id', 33]]);
        $company->method('save')->willReturn(true);
        $company->expects($this->exactly(2))->method('attachTags')->with(['Импорт']);

        $contacts = $this->createMock(Contacts::class);
        $contacts->expects($this->once())->method('create')->willReturn($contact);
        $contacts->expects($this->once())->method('find')->with(11)->willReturn($contact);
        $leads = $this->createMock(Leads::class);
        $leads->expects($this->once())->method('find')->with(22)->willReturn($lead);
        $companies = $this->createMock(Companies::class);
        $companies->expects($this->once())->method('create')->willReturn($company);
        $companies->expects($this->once())->method('find')->with(33)->willReturn($company);
        $client = $this->createMock(Client::class);
        $client->service = $this->createMock(Oauthapi::class);
        $client->service->method('__call')->willReturnMap([
            ['contacts', [], $contacts], ['leads', [], $leads], ['companies', [], $companies],
        ]);
        $this->app->bind(Client::class, fn () => $client);

        $job = new ProcessImportRow($this->setting->id, $record->id);
        $job->handle();
        $this->assertSame(ImportRecord::STATUS_FAILED, $record->refresh()->status);
        $this->assertStringContainsString('привязку компании', $record->error_message);
        $this->assertSame([11, 22, 33], [$record->contact_id, $record->lead_id, $record->company_id]);

        $job->handle();
        $this->assertSame(ImportRecord::STATUS_COMPLETED, $record->refresh()->status);
        $this->assertNull($record->error_message);
    }

    public function test_timeout_preserves_saved_ids_and_does_not_overwrite_a_completed_row(): void
    {
        $record = $this->setting->records()->create(['user_id' => 1, 'lead_id' => 44]);
        $job = new ProcessImportRow($this->setting->id, $record->id);
        $job->failed(new TimeoutExceededException());
        $this->assertSame(ImportRecord::STATUS_FAILED, $record->refresh()->status);
        $this->assertStringContainsString('время выгрузки', $record->error_message);
        $this->assertSame(44, $record->lead_id);

        $record->update(['status' => ImportRecord::STATUS_COMPLETED, 'error_message' => null]);
        $job->failed(new TimeoutExceededException());
        $this->assertSame(ImportRecord::STATUS_COMPLETED, $record->refresh()->status);
        $this->assertNull($record->error_message);
    }

    public function test_missing_mapped_tag_column_fails_before_creating_a_lead(): void
    {
        $this->setting->update(['lead_tag_column' => 'Теги']);
        $record = $this->setting->records()->create(['user_id' => 1, 'row_data' => ['Название' => 'Тест']]);
        $this->app->bind(Client::class, fn () => $this->createMock(Client::class));
        (new ProcessImportRow($this->setting->id, $record->id))->handle();
        $this->assertSame(ImportRecord::STATUS_FAILED, $record->refresh()->status);
        $this->assertStringContainsString('Столбец «Теги» не найден', $record->error_message);
        $this->assertNull($record->lead_id);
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
