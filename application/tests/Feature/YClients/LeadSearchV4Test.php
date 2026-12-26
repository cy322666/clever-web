<?php

namespace Tests\Feature\YClients;

use App\Models\Core\Account;
use App\Models\Integrations\YClients\Record;
use App\Services\amoCRM\Client;
use App\Services\YClients\Leads;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\TestCase;
use Ufee\Amo\Models\Lead;
use Ufee\Amo\Oauthapi;

class LeadSearchV4Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'alerts.enabled' => false]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Http::preventStrayRequests();
        Sleep::fake();
        Schema::create('yclients_records', function (Blueprint $table): void {
            $table->id();
            foreach (['account_id', 'company_id', 'record_id', 'lead_id'] as $key) $table->integer($key)->nullable();
        });
    }

    public function test_empty_v4_relationships_never_trigger_an_unfiltered_lead_query(): void
    {
        $api = $this->api();
        $api->expects($this->once())->method('requestV4')->with('GET', '/api/v4/contacts/77', [], ['with' => 'leads'])->willReturn($this->contact([]));
        $this->assertNull(Leads::searchForRecord($api, 77, $this->record(), [901], 10));
    }

    public function test_closed_exact_match_after_page_one_wins_over_open_candidate(): void
    {
        $api = $this->api(43);
        $calls = 0;
        $api->expects($this->exactly(3))->method('requestV4')->willReturnCallback(function ($method, $path, $payload, $query) use (&$calls): array {
            $this->assertSame('GET', $method);
            $calls++;
            if ($calls === 1) return $this->contact([42, 43]);
            $this->assertSame('/api/v4/leads', $path);
            $this->assertSame([42, 43], $query['filter']['id']);
            $this->assertSame($calls - 1, $query['page']);
            return $calls === 2
                ? ['_embedded' => ['leads' => [$this->row(42)]], '_links' => ['next' => ['href' => 'unused']]]
                : ['_embedded' => ['leads' => [$this->row(43, ' 1000 ', 142, 999)]]];
        });
        $this->assertSame(43, Leads::searchForRecord($api, 77, $this->record(), [901], 10)->id);
    }

    public function test_relationship_ids_are_batched_and_all_batches_are_checked(): void
    {
        $api = $this->api(); $ids = range(1, 201); $chunks = [];
        $api->expects($this->exactly(4))->method('requestV4')->willReturnCallback(function ($method, $path, $payload, $query) use ($ids, &$chunks): array {
            $this->assertSame('GET', $method);
            if ($path === '/api/v4/contacts/77') return $this->contact($ids);
            $chunk = $query['filter']['id']; $chunks[] = count($chunk);
            return ['_embedded' => ['leads' => array_map(fn ($id) => $this->row($id, 'other', 142), $chunk)]];
        });
        $this->assertNull(Leads::searchForRecord($api, 77, $this->record(), [901], 10));
        $this->assertSame([100, 100, 1], $chunks);
    }

    public function test_missing_current_lead_stops_without_creating(): void
    {
        $api = $this->api();
        $api->method('requestV4')->willReturnOnConsecutiveCalls($this->contact([42, 43]), ['_embedded' => ['leads' => [$this->row(42, '1000')]]]);
        $this->expectExceptionMessage('Incomplete amoCRM v4 lead list');
        Leads::searchForRecord($api, 77, $this->record(), [901], 10);
    }

    public function test_duplicate_exact_matches_are_not_chosen_arbitrarily(): void
    {
        $api = $this->api();
        $api->method('requestV4')->willReturnOnConsecutiveCalls($this->contact([42, 43]), ['_embedded' => ['leads' => [$this->row(42, '1000'), $this->row(43, 1000)]]]);
        $this->expectExceptionMessage('Multiple amoCRM leads match');
        Leads::searchForRecord($api, 77, $this->record(), [901], 10);
    }

    public function test_foreign_account_or_contact_or_unrequested_lead_is_rejected(): void
    {
        foreach ([['account_id' => 999], ['id' => 99], ['_embedded' => ['contacts' => [['id' => 88]]]], ['is_deleted' => true]] as $change) {
            $api = $this->api();
            $api->method('requestV4')->willReturnOnConsecutiveCalls($this->contact([42]), ['_embedded' => ['leads' => [array_replace($this->row(42), $change)]]]);
            try {
                Leads::searchForRecord($api, 77, $this->record(), [901], 10);
                $this->fail('Invalid relationship must stop processing.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Unexpected amoCRM v4 lead', $e->getMessage());
            }
        }
    }

    public function test_another_branch_cannot_claim_an_exact_match(): void
    {
        DB::table('yclients_records')->insert(['account_id' => 124, 'company_id' => 20, 'record_id' => 1000, 'lead_id' => 42]);
        $api = $this->api();
        $api->method('requestV4')->willReturnOnConsecutiveCalls($this->contact([42]), ['_embedded' => ['leads' => [$this->row(42, '1000')]]]);
        $this->expectExceptionMessage('linked to another record');
        Leads::searchForRecord($api, 77, $this->record(), [901], 10);
    }

    public function test_free_fallback_skips_other_records_pipelines_closed_and_local_owners(): void
    {
        DB::table('yclients_records')->insert(['account_id' => 124, 'company_id' => 10, 'record_id' => 2000, 'lead_id' => 45]);
        $api = $this->api(46);
        $rows = [$this->row(42, '2000'), $this->row(43, null, 142), $this->row(44, null, 101, 999), $this->row(45), $this->row(46)];
        $api->method('requestV4')->willReturnOnConsecutiveCalls($this->contact(range(42, 46)), ['_embedded' => ['leads' => $rows]]);
        $this->assertSame(46, Leads::searchForRecord($api, 77, $this->record(), [901], [10])->id);
    }

    public function test_403_and_429_are_not_treated_as_empty_searches(): void
    {
        foreach ([403, 429] as $code) {
            $api = $this->api();
            $api->expects($this->once())->method('requestV4')->willThrowException(new \RuntimeException('HTTP '.$code, $code));
            try {
                Leads::searchForRecord($api, 77, $this->record(), [901], 10);
                $this->fail('HTTP error must propagate.');
            } catch (\RuntimeException $e) {
                $this->assertSame($code, $e->getCode());
            }
        }
    }

    public function test_read_transport_retry_starts_from_fresh_contact_relationships(): void
    {
        $api = $this->api(); $calls = 0;
        $api->expects($this->exactly(2))->method('requestV4')->willReturnCallback(function () use (&$calls): array {
            if (++$calls === 1) throw new \Exception('amoCRM API v4 error: GET /api/v4/contacts/77 returned 503: unavailable');
            return $this->contact([]);
        });
        $this->assertNull(Leads::searchForRecord($api, 77, $this->record(), [901], 10));
    }

    public function test_malformed_or_wrong_contact_is_rejected(): void
    {
        foreach ([['id' => 77], array_replace($this->contact([]), ['id' => 88]), $this->contact([0])] as $response) {
            $api = $this->api(); $api->method('requestV4')->willReturn($response);
            try {
                Leads::searchForRecord($api, 77, $this->record(), [901], 10);
                $this->fail('Invalid contact must stop processing.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Invalid amoCRM v4 contact', $e->getMessage());
            }
        }
    }

    private function api(?int $selected = null): Client
    {
        $api = $this->createMock(Client::class);
        $api->account = (new Account())->forceFill(['id' => 124]);
        $api->service = $this->createMock(Oauthapi::class);
        if ($selected === null) {
            $api->service->expects($this->never())->method('__call');
        } else {
            $lead = $this->createMock(Lead::class);
            $lead->method('__get')->willReturnCallback(fn ($key) => $key === 'id' ? $selected : null);
            $service = $this->createMock(\Ufee\Amo\Services\Leads::class);
            $service->expects($this->once())->method('find')->with($selected)->willReturn($lead);
            $api->service->expects($this->once())->method('__call')->with('leads')->willReturn($service);
        }
        return $api;
    }

    private function record(): Record
    {
        return (new Record())->forceFill(['id' => 1, 'account_id' => 124, 'company_id' => 10, 'record_id' => 1000]);
    }

    private function contact(array $ids): array
    {
        return ['id' => 77, 'account_id' => 100, '_embedded' => ['leads' => array_map(fn ($id) => ['id' => $id], $ids)]];
    }

    private function row(int $id, mixed $recordId = null, int $status = 101, int $pipeline = 10): array
    {
        return ['id' => $id, 'account_id' => 100, 'status_id' => $status, 'pipeline_id' => $pipeline,
            'custom_fields_values' => [['field_id' => 901, 'values' => [['value' => $recordId]]]],
            '_embedded' => ['contacts' => [['id' => 77]]]];
    }
}
