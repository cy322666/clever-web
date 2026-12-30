<?php

namespace Tests\Unit\Integrations;

use App\Console\Commands\ImportExcel\SendRow;
use App\Services\amoCRM\Models\Contacts;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use Ufee\Amo\Base\Collections\Collection;
use Ufee\Amo\Base\Models\CustomField\EmailField;
use Ufee\Amo\Base\Models\CustomField\PhoneField;
use Ufee\Amo\Base\Models\CustomField\TextField;
use Ufee\Amo\Models\Contact;
use Ufee\Amo\Models\EntityCustomFields;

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
            (7, 'contacts', 1, 104, 'Должность', 'text', NULL)");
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
        Contacts::update($contact, $data);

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

    private function prepare(array $row): array|bool
    {
        $command = new class extends SendRow {
            public function mapContact(array $row): array|bool
            {
                $this->row = $row;
                return $this->prepareRowData([
                    ['excel_column' => 'Должность', 'field_id' => '101'],
                    ['excel_column' => 'Телефон', 'field_id' => '102'],
                    ['excel_column' => 'Email', 'field_id' => '103'],
                ], 7, 'contacts');
            }
        };

        return $command->mapContact($row);
    }
}
