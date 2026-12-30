<?php

namespace Tests\Unit\Integrations;

use App\Console\Commands\ImportExcel\SendRow;
use App\Services\amoCRM\Models\Companies;
use App\Services\amoCRM\Models\Contacts;
use App\Services\amoCRM\Models\Leads;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use Ufee\Amo\Base\Collections\Collection;
use Ufee\Amo\Base\Models\CustomField\CheckboxField;
use Ufee\Amo\Base\Models\CustomField\DateField;
use Ufee\Amo\Base\Models\CustomField\EmailField;
use Ufee\Amo\Base\Models\CustomField\MultiSelectField;
use Ufee\Amo\Base\Models\CustomField\NumericField;
use Ufee\Amo\Base\Models\CustomField\PhoneField;
use Ufee\Amo\Base\Models\CustomField\RadioButtonField;
use Ufee\Amo\Base\Models\CustomField\SelectField;
use Ufee\Amo\Base\Models\CustomField\TextField;
use Ufee\Amo\Models\Company;
use Ufee\Amo\Models\Contact;
use Ufee\Amo\Models\EntityCustomFields;
use Ufee\Amo\Models\Lead;

class ImportExcelContactFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'excel_fields',
            'database.connections.excel_fields' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        DB::purge('excel_fields');
        DB::statement('CREATE TABLE amocrm_fields (user_id INTEGER, entity_type TEXT, active INTEGER, field_id INTEGER, name TEXT, type TEXT, code TEXT)');
        DB::statement("INSERT INTO amocrm_fields VALUES
            (8, 'contacts', 1, 101, 'Чужое поле', 'text', NULL),
            (7, 'companies', 1, 101, 'Компания', 'text', NULL),
            (7, 'contacts', 1, 101, 'Должность', 'text', 'POSITION'),
            (7, 'contacts', 1, 102, 'Телефон', 'multitext', 'PHONE'),
            (7, 'contacts', 1, 103, 'Email', 'multitext', 'EMAIL'),
            (7, 'contacts', 1, 104, 'Должность', 'text', NULL),
            (7, 'leads', 1, 201, 'Группа', 'text', NULL),
            (7, 'leads', 1, 202, 'Группа', 'text', NULL),
            (7, 'leads', 1, 203, 'Количество', 'numeric', NULL),
            (7, 'leads', 1, 204, 'Оплата', 'checkbox', NULL),
            (7, 'leads', 1, 205, 'Дата', 'date', NULL),
            (7, 'leads', 1, 206, 'Регион', 'select', NULL),
            (7, 'leads', 1, 207, 'Участки', 'multiselect', NULL),
            (7, 'leads', 1, 208, 'Направление', 'radiobutton', NULL),
            (7, 'companies', 1, 302, 'Телефон', 'multitext', 'PHONE')");
        DB::statement('ALTER TABLE amocrm_fields ADD COLUMN enums TEXT');
        DB::table('amocrm_fields')->whereIn('field_id', [206, 207, 208])->update([
            'enums' => json_encode([['id' => 22, 'value' => 'Север'], ['id' => 33, 'value' => 'Юг']]),
        ]);
    }

    public function test_contact_fields_are_saved_by_id_alongside_phone_and_email(): void
    {
        $data = $this->prepare(['Должность' => '  Директор  ', 'Телефон' => '+70000000000', 'Email' => 'test@example.org']);
        $this->assertSame(['+70000000000'], $data['Телефоны']);
        $this->assertSame(['test@example.org'], $data['Emails']);

        $fields = new Collection([
            new TextField(['id' => 104, 'name' => 'Должность', 'values' => []]),
            new TextField(['id' => 101, 'name' => 'Должность', 'values' => []]),
            new PhoneField(['id' => 102, 'name' => 'Телефон', 'values' => [], 'field' => (object) ['enums' => [1 => 'WORK']]]),
            new EmailField(['id' => 103, 'name' => 'Email', 'values' => [], 'field' => (object) ['enums' => [1 => 'WORK']]]),
        ]);
        $custom = new EntityCustomFields($fields);
        $contact = $this->createMock(Contact::class);
        $contact->method('cf')->willReturnCallback(fn ($name = null) => $name ? $custom->byName($name) : $custom);
        $contact->expects($this->once())->method('save')->willReturn(true);
        Contacts::update($contact, ['cf' => $data['cf']]);

        $sent = collect($custom->getChangedApiRaw())->keyBy('id');
        $this->assertCount(3, $sent);
        $this->assertSame('Директор', $sent[101]['values'][0]->value);
        $this->assertSame('+70000000000', $sent[102]['values'][0]->value);
        $this->assertSame('test@example.org', $sent[103]['values'][0]->value);
        $this->assertFalse($sent->has(104));
    }

    public function test_empty_cells_do_not_clear_fields(): void
    {
        $this->assertFalse($this->prepare(['Должность' => '  ']));
    }

    public function test_missing_contact_field_stops_the_row_before_save(): void
    {
        $fields = new Collection();
        $contact = $this->createMock(Contact::class);
        $contact->method('cf')->willReturn(new EntityCustomFields($fields));
        $contact->expects($this->never())->method('save');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('№101');
        Contacts::update($contact, $this->prepare(['Должность' => 'Директор']));
    }

    public function test_unconfirmed_save_is_an_error(): void
    {
        $contact = $this->createMock(Contact::class);
        $contact->expects($this->once())->method('save')->willReturn(false);
        $this->expectException(RuntimeException::class);
        Contacts::update($contact);
    }

    public function test_lead_custom_fields_are_serialized_by_id_and_type(): void
    {
        $options = (object) ['enums' => (object) [22 => 'Север', 33 => 'Юг']];
        $fields = new Collection([
            new TextField(['id' => 201, 'name' => 'Группа', 'values' => []]),
            new TextField(['id' => 202, 'name' => 'Группа', 'values' => []]),
            new NumericField(['id' => 203, 'values' => []]),
            new CheckboxField(['id' => 204, 'values' => []]),
            new DateField(['id' => 205, 'values' => []]),
            new SelectField(['id' => 206, 'values' => [], 'field' => $options]),
            new MultiSelectField(['id' => 207, 'values' => [], 'field' => $options]),
            new RadioButtonField(['id' => 208, 'values' => [], 'field' => $options]),
        ]);
        $custom = new EntityCustomFields($fields);
        $lead = $this->createMock(Lead::class);
        $lead->method('cf')->willReturn($custom);
        $lead->expects($this->once())->method('save')->willReturn(true);
        $data = $this->prepare([
            201 => 'А', 202 => 'Б', 203 => '0', 204 => 'Нет', 205 => '30.12.2026',
            206 => 'север', 207 => 'Юг, Север, Юг', 208 => 'Юг',
        ], 'leads');
        Leads::update($lead, [], $data['cf']);

        $sent = collect($custom->getChangedApiRaw())->keyBy('id');
        $this->assertCount(8, $sent);
        $this->assertSame('А', $sent[201]['values'][0]->value);
        $this->assertSame('Б', $sent[202]['values'][0]->value);
        $this->assertSame(0, $sent[203]['values'][0]->value);
        $this->assertSame(0, $sent[204]['values'][0]->value);
        $this->assertSame('2026-12-30', $sent[205]['values'][0]->value);
        $this->assertEquals(22, $sent[206]['values'][0]['value']);
        $this->assertEquals([33, 22], $sent[207]['values']);
        $this->assertSame(33, $sent[208]['values'][0]->value);
    }

    public function test_company_fields_and_multiple_numbers_use_selected_ids(): void
    {
        $fields = new Collection([
            new TextField(['id' => 301, 'name' => 'Телефон', 'values' => []]),
            new PhoneField(['id' => 302, 'name' => 'Телефон', 'values' => [], 'field' => (object) ['enums' => [1 => 'WORK']]]),
            new TextField(['id' => 101, 'name' => 'Компания', 'values' => []]),
        ]);
        $custom = new EntityCustomFields($fields);
        $company = $this->createMock(Company::class);
        $company->method('cf')->willReturn($custom);
        $company->expects($this->once())->method('save')->willReturn(true);
        $data = $this->prepare([101 => 'ООО', 302 => '+70000000001', 'Второй' => '+70000000002'], 'companies', [302 => 302, 'Второй' => 302]);
        Companies::update($company, ['cf' => $data['cf']]);

        $sent = collect($custom->getChangedApiRaw())->keyBy('id');
        $this->assertCount(2, $sent);
        $this->assertSame('ООО', $sent[101]['values'][0]->value);
        $this->assertSame(['+70000000001', '+70000000002'], array_column($sent[302]['values'], 'value'));
    }

    public function test_invalid_values_cannot_be_partially_imported(): void
    {
        foreach ([203 => '12abc', 204 => 'возможно', 205 => '31.02.2026', 207 => 'Юг, Запад'] as $id => $value) {
            try {
                $this->prepare([$id => $value], 'leads');
                $this->fail("Поле №{$id} приняло неверное значение.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString("№{$id}", $e->getMessage());
            }
        }
    }

    public function test_absent_column_is_distinct_from_a_blank_cell(): void
    {
        $this->expectExceptionMessage('Столбец «Должность» не найден');
        $this->prepare([], 'contacts', ['Должность' => 101]);
    }

    private function prepare(array $row, string $entity = 'contacts', array $columns = []): array|bool
    {
        $command = new class extends SendRow {
            public function map(array $row, string $entity, array $columns): array|bool
            {
                $this->row = $row;
                $mapping = [];
                foreach ($columns as $column => $id) {
                    $mapping[] = ['excel_column' => $column, 'field_id' => $id];
                }
                return $this->prepareRowData($mapping, 7, $entity);
            }
        };

        $ids = ['Должность' => 101, 'Телефон' => 102, 'Email' => 103];
        foreach ($row as $key => $value) {
            $columns[$key] ??= $ids[$key] ?? $key;
        }

        return $command->map($row, $entity, $columns);
    }
}
