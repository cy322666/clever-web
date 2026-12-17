<?php

namespace Tests\Feature\Vetmanager;

use App\Models\Core\Account;
use App\Models\Integrations\Vetmanager\DailyInvoiceDeal;
use App\Models\Integrations\Vetmanager\Setting;
use App\Services\Vetmanager\AmoCrmGateway;
use App\Services\Vetmanager\ContactSynchronizer;
use App\Services\Vetmanager\InvoiceSynchronizer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class InvoiceSynchronizerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('users', fn (Blueprint $table) => $table->id());
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->boolean('active');
        });
        Schema::create('yclients_settings', fn (Blueprint $table) => $table->id());
        require_once database_path('migrations/2025_12_16_190852_create_records_table.php');
        (new \CreateRecordsTable)->up();
        (require database_path('migrations/2026_09_07_120000_create_vetmanager_integration_tables.php'))->up();
        (require database_path('migrations/2026_12_15_120000_add_vetmanager_invoice_sync.php'))->up();
    }

    public function test_owner_totals_reuse_an_open_deal_and_create_only_when_needed(): void
    {
        DB::table('users')->insert(['id' => 1]);
        DB::table('accounts')->insert(['id' => 10, 'active' => true]);
        $setting = Setting::query()->create([
            'user_id' => 1,
            'account_id' => 10,
            'active' => true,
            'base_url' => 'clinic.vetmanager.ru',
            'api_key' => 'test-key',
            'timezone' => 'Europe/Moscow',
            'status_id_came' => '100.142',
            'sync_price' => false,
            'sync_source' => Setting::SOURCE_INVOICES,
        ]);
        $client = ['id' => '45', 'first_name' => 'Анна', 'cell_phone' => '79001234567'];
        $invoices = [
            501 => ['id' => '501', 'invoice_date' => '2026-12-15 13:00:00', 'pet_id' => '4', 'clinic_id' => '1',
                'client_id' => '45', 'client' => $client, 'amount' => '1600.30', 'status' => 'exec'],
            502 => ['id' => '502', 'invoice_date' => '2026-12-15 14:00:00', 'pet_id' => '5', 'clinic_id' => '2',
                'client_id' => '45', 'client' => $client, 'amount' => '400.30', 'status' => 'exec'],
            503 => ['id' => '503', 'invoice_date' => '2026-12-15 15:00:00', 'pet_id' => '4', 'clinic_id' => '1',
                'client_id' => '45', 'client' => $client, 'amount' => '900.00', 'status' => 'save'],
        ];

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$invoices) {
            $url = parse_url($request->url());
            if (preg_match('~^/rest/api/Invoice/(\d+)$~', $url['path'], $match)) {
                return isset($invoices[$match[1]])
                    ? Http::response(['success' => true, 'data' => ['invoice' => $invoices[$match[1]]]])
                    : Http::response([], 404);
            }
            if ($url['path'] !== '/rest/api/Invoice') {
                throw new RuntimeException('Unexpected Vetmanager API request: '.$request->url());
            }
            parse_str($url['query'], $query);
            $filter = json_decode($query['filter'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['client_id', 'invoice_date', 'invoice_date'], array_column($filter, 'property'));
            $found = array_values(array_filter($invoices, fn (array $invoice): bool => $invoice['client_id'] === $filter[0]['value']
                && $invoice['invoice_date'] >= $filter[1]['value'] && $invoice['invoice_date'] < $filter[2]['value']));

            return Http::response(['success' => true, 'data' => ['totalCount' => count($found), 'invoice' => $found]]);
        });

        $amo = new class extends AmoCrmGateway
        {
            public array $leads = [601 => [
                'id' => 601, 'account_id' => 110, 'pipeline_id' => 100, 'status_id' => 111, 'price' => 0,
                '_embedded' => ['contacts' => [['id' => 1001]]],
            ]];

            public array $relatedLeadIds = [601];

            public array $notes = [];

            public function request(Account $account, string $method, string $path, array $payload = [], array $query = []): array
            {
                return match ([$method, $path]) {
                    ['GET', '/api/v4/contacts'] => ['_embedded' => ['contacts' => []]],
                    ['POST', '/api/v4/contacts'] => ['_embedded' => ['contacts' => [['id' => 1001]]]],
                    ['GET', '/api/v4/contacts/1001'] => ['id' => 1001, 'account_id' => 110, 'custom_fields_values' => [[
                        'field_code' => 'PHONE', 'values' => [['value' => '+79001234567']],
                    ]], '_embedded' => ['leads' => array_map(fn (int $id): array => ['id' => $id], $this->relatedLeadIds)]],
                    ['GET', '/api/v4/leads'] => ['_embedded' => ['leads' => array_values(
                        array_intersect_key($this->leads, array_flip($query['filter']['id'] ?? [])),
                    )]],
                    ['POST', '/api/v4/leads'] => $this->storeLead($payload[0]),
                    ['GET', '/api/v4/leads/601'] => $this->leads[601],
                    ['GET', '/api/v4/leads/602'] => $this->leads[602],
                    ['PATCH', '/api/v4/leads/601'] => $this->leads[601] = array_replace($this->leads[601], $payload),
                    ['PATCH', '/api/v4/leads/602'] => $this->leads[602] = array_replace($this->leads[602], $payload),
                    ['PATCH', '/api/v4/leads/604'] => $this->leads[604] = array_replace($this->leads[604], $payload),
                    ['GET', '/api/v4/leads/601/notes'], ['GET', '/api/v4/leads/602/notes'], ['GET', '/api/v4/leads/604/notes'] => [],
                    ['POST', '/api/v4/leads/601/notes'], ['POST', '/api/v4/leads/602/notes'], ['POST', '/api/v4/leads/604/notes'] => $this->storeNote($payload[0]),
                    ['PATCH', '/api/v4/leads/601/notes/801'] => $this->notes[801] = $payload,
                    ['PATCH', '/api/v4/leads/602/notes/802'] => $this->notes[802] = $payload,
                    default => throw new RuntimeException('Unexpected amoCRM request: '.$method.' '.$path),
                };
            }

            private function storeLead(array $lead): array
            {
                $id = 601 + count($this->leads);
                $this->leads[$id] = ['id' => $id, ...$lead];

                return ['_embedded' => ['leads' => [['id' => $id]]]];
            }

            private function storeNote(array $note): array
            {
                $id = 801 + count($this->notes);
                $this->notes[$id] = $note;

                return ['_embedded' => ['notes' => [['id' => $id]]]];
            }
        };
        $sync = new InvoiceSynchronizer($amo, new ContactSynchronizer($amo));

        $sync->synchronize($setting, '503', 'invoiceAdd', '45', '2026-12-15 15:00:00');
        $this->assertCount(1, $amo->leads);
        $this->assertSame(0, $amo->leads[601]['price']);

        $sync->synchronize($setting, '501', 'invoiceRun', '45', '2026-12-15 13:00:00');
        $sync->synchronize($setting, '502', 'invoiceRun', '45', '2026-12-15 14:00:00');
        $this->assertCount(1, $amo->leads);
        $this->assertSame(2001, $amo->leads[601]['price']);
        $this->assertSame(142, $amo->leads[601]['status_id']);
        $this->assertSame(['501', '502'], DailyInvoiceDeal::query()->where('lead_id', 601)->firstOrFail()->invoice_ids);
        $this->assertStringContainsString('№501', $amo->notes[801]['params']['text']);
        $this->assertStringContainsString('№502', $amo->notes[801]['params']['text']);
        $this->assertStringNotContainsString('№503', $amo->notes[801]['params']['text']);

        $amo->leads[601]['status_id'] = 111;
        $sync->synchronize($setting, '502', 'invoiceRun', '45', '2026-12-15 14:00:00');
        $this->assertCount(1, $amo->leads);
        $this->assertSame(2001, $amo->leads[601]['price']);
        $this->assertSame(142, $amo->leads[601]['status_id']);

        $invoices[501]['invoice_date'] = '2026-12-16 16:00:00';
        $sync->synchronize($setting, '501', 'invoiceEdit', '45', '2026-12-16 16:00:00');
        $this->assertCount(2, $amo->leads);
        $this->assertSame(400, $amo->leads[601]['price']);
        $this->assertSame(1600, $amo->leads[602]['price']);
        $this->assertSame(142, $amo->leads[602]['status_id']);

        $amo->leads[601]['status_id'] = 143;
        unset($invoices[502]);
        $sync->synchronize($setting, '502', 'invoiceRollback', null, null);
        $this->assertSame(0, $amo->leads[601]['price']);
        $this->assertSame(143, $amo->leads[601]['status_id']);
        $this->assertSame([], DailyInvoiceDeal::query()->where('lead_id', 601)->firstOrFail()->invoice_ids);
        $this->assertCount(2, $amo->notes);
        $this->assertStringContainsString('Проведённых счетов нет.', $amo->notes[801]['params']['text']);

        $amo->leads[603] = array_replace($amo->leads[601], ['id' => 603, 'status_id' => 111]);
        $amo->leads[604] = array_replace($amo->leads[603], ['id' => 604]);
        $amo->relatedLeadIds = [601, 603, 604];
        $invoices[504] = array_replace($invoices[501], ['id' => '504', 'invoice_date' => '2026-12-17 16:00:00']);

        try {
            $sync->synchronize($setting, '504', 'invoiceRun', '45', '2026-12-17 16:00:00');
            $this->fail('Expected multiple open deals to block automatic assignment.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('несколько открытых сделок', $failure->getMessage());
        }

        $this->assertCount(4, $amo->leads);
        $this->assertNull(DailyInvoiceDeal::query()->where('invoice_date', '2026-12-17')->firstOrFail()->lead_id);

        DB::table('yclients_settings')->insert(['id' => 1]);
        DB::table('yclients_records')->insert([
            ['account_id' => 10, 'user_id' => 1, 'setting_id' => 1, 'lead_id' => 603, 'datetime' => '2026-12-14 09:00:00', 'attendance' => 1],
            ['account_id' => 10, 'user_id' => 1, 'setting_id' => 1, 'lead_id' => 604, 'datetime' => '2026-12-17 13:00:00', 'attendance' => 1],
        ]);

        $sync->synchronize($setting, '504', 'invoiceRun', '45', '2026-12-17 16:00:00');
        $this->assertCount(4, $amo->leads);
        $this->assertSame(1600, $amo->leads[604]['price']);
        $this->assertSame(142, $amo->leads[604]['status_id']);
        $this->assertSame(['504'], DailyInvoiceDeal::query()->where('lead_id', 604)->firstOrFail()->invoice_ids);
    }
}
