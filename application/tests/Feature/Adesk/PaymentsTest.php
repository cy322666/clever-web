<?php

namespace Tests\Feature\Adesk;

use App\Filament\Resources\Integrations\Adesk\AdeskResource;
use App\Filament\Resources\Integrations\Adesk\Pages\EditAdesk;
use App\Filament\Resources\Integrations\Adesk\Pages\SyncHistory;
use App\Jobs\Payments\ProcessSync;
use App\Models\App;
use App\Models\Integrations\Adesk\Setting;
use App\Models\Payments\Sync;
use App\Models\User;
use App\Services\Payments\Adesk\Api;
use Filament\Facades\Filament;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentsTest extends TestCase
{
    private Setting $setting;

    private array $remote = [];

    private array $writes = [];

    private array $crm = [];

    private bool $amoAdmin = true;

    private int $pipeline = 5;

    private bool $timeout = false;

    private bool $newContractor = false;

    private bool $noImported = false;

    private int $price = 300000;

    private bool $throttled = false;

    private bool $failRequisites = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'database.default' => 'adesk_test',
            'database.connections.adesk_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'services.amocrm.widgets.adesk' => ['client_id' => 'app-id', 'client_secret' => 'test-secret',
                'redirect_uri' => 'https://platform.example/api/amocrm/install/adesk'],
            'cache.default' => 'array', 'session.driver' => 'array',
        ]);
        DB::purge('adesk_test');
        Queue::fake();
        $this->travelTo(today()->setDate(2026, 12, 1)->setTime(12, 1));
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, active BOOLEAN, is_root BOOLEAN, crm_provider TEXT, name TEXT, email TEXT)');
        DB::statement('CREATE TABLE accounts (id INTEGER PRIMARY KEY, user_id INTEGER, amo_account_id INTEGER, widget TEXT,
            active BOOLEAN, subdomain TEXT, zone TEXT, client_id TEXT, client_secret TEXT, redirect_uri TEXT,
            access_token TEXT, refresh_token TEXT, expires_in INTEGER, created_at INTEGER, code TEXT)');
        DB::statement('CREATE TABLE apps (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, setting_id INTEGER,
            status INTEGER, resource_name TEXT, expires_tariff_at DATE, created_at DATETIME, updated_at DATETIME)');
        DB::statement("INSERT INTO users VALUES (1,1,1,'amocrm','Test','test@example.com')");
        DB::statement("INSERT INTO accounts VALUES (1,1,777,'adesk',1,'demo','ru','app-id','test-secret',
            'https://platform.example/api/amocrm/install/adesk','access','refresh',31536000,".now()->timestamp.',NULL)');
        (require database_path('migrations/2026_12_28_100000_create_payment_tables.php'))->up();
        $this->setting = (new Setting)->forceFill([
            'user_id' => 1, 'account_id' => 1, 'active' => true, 'enabled' => true, 'amo_account_id' => 777,
            'api_token' => 'secret-adesk', 'catalog' => ['banks' => [8 => 'Р/с'], 'categories' => [2 => 'Продажи']],
            'settings' => [
                'bank_id' => 8, 'category_id' => 2, 'inn' => 'leads:12', 'pipelines' => [5],
                'fields' => ['paid' => 23, 'balance' => 24, 'percent' => 25, 'overdue' => 26],
                'actions' => [
                    'partial' => ['stage' => '5.61', 'task' => 'Проверить остаток', 'minutes' => 30],
                    'full' => ['stage' => '5.62', 'field' => 27, 'value' => 'Закрыт', 'task' => 'Выдать заказ'],
                    'overdue' => ['task' => 'Напомнить об оплате'],
                ],
            ],
        ]);
        $this->setting->save();
        App::create(['name' => 'adesk', 'user_id' => 1, 'setting_id' => 1, 'status' => 1, 'resource_name' => AdeskResource::class]);
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->http($request));
    }

    private function http(Request $request)
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $body = $request->data();
        if (str_starts_with($request->url(), 'https://demo.amocrm.ru/')) {
            if ($path === '/api/v4/users/93') {
                return Http::response(['id' => 93, 'rights' => ['is_admin' => $this->amoAdmin, 'is_active' => true]]);
            }
            if ($request->method() === 'GET' && preg_match('~/leads/(\d+)$~', $path, $m)) {
                return Http::response(['id' => (int) $m[1], 'price' => $this->price, 'pipeline_id' => $this->pipeline,
                    'responsible_user_id' => 51, 'name' => 'ООО Тест', 'custom_fields_values' => [
                        ['field_id' => 12, 'values' => [['value' => '0012345678']]],
                    ]]);
            }
            $this->crm[] = [$path, $body];

            return Http::response(['_embedded' => ['tasks' => [['id' => 91]], 'notes' => [['id' => 92]]], 'id' => 1]);
        }
        $this->assertSame('api.adesk.ru', parse_url($request->url(), PHP_URL_HOST));
        if (str_starts_with($path, '/v1/')) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame('secret-adesk', $query['api_token']);
        } else {
            $this->assertTrue($request->hasHeader('X-API-Token', 'secret-adesk'));
            $this->assertStringNotContainsString('secret-adesk', $request->url());
        }
        $ok = fn ($data) => Http::response(['success' => true] + $data);
        $read = function ($r) {
            if ($this->noImported) {
                unset($r['importedId']);
            }

            return $r;
        };
        if ($request->method() === 'POST') {
            $this->writes[] = [$path, $body];
        }
        if (preg_match('~^/v1/transaction/(\d+)$~', $path, $m)) {
            return isset($this->remote[$m[1]]) ? $ok(['transaction' => $read($this->remote[$m[1]])])
                : Http::response(['success' => false, 'code' => 404], 404);
        }
        switch ($path) {
            case '/v1/bank-accounts':
                return $ok(['bankAccounts' => [['id' => 8, 'name' => 'Р/с', 'currency' => 'RUR'], ['id' => 11, 'name' => 'USD', 'currency' => 'USD']]]);
            case '/v1/transactions/categories':
                return $ok(['categories' => [['id' => 2, 'type' => 1, 'name' => 'Продажи'], ['id' => 9, 'type' => 2, 'name' => 'Расходы']]]);
            case '/v1/projects':
                return $ok(['projects' => [['id' => 55, 'name' => 'Стройка']]]);
            case '/v1/contractors':
                $this->assertSame('0012345678', $query['inn']);

                return $ok(['contractors' => $this->newContractor ? [] : [['id' => 13, 'name' => 'ООО Тест']]]);
            case '/v1/contractor':
                return $ok(['contractor' => ['id' => 13, 'name' => 'ООО Тест']]);
            case '/v1/requisites':
                if ($this->failRequisites) {
                    $this->failRequisites = false;

                    return Http::response(['success' => false, 'code' => 429], 429);
                }
                $this->newContractor = false;

                return $ok([]);
            case '/v1/transactions':
                $this->assertSame('13', $query['contractor']);

                return $ok(['transactions' => array_map($read, array_values($this->remote)), 'recordsFiltered' => count($this->remote)]);
            case '/v2/transactions/create':
            case '/v2/transactions/update':
                if ($this->throttled) {
                    $this->throttled = false;

                    return Http::response(['success' => false, 'code' => 429], 429);
                }
                $p = $body['transactions'][0];
                $this->assertTrue($p['isPlanned']);
                $id = isset($p['id']) ? $p['id'] + 100 : 100 + count($this->remote);
                $old = $this->remote[$p['id'] ?? 0] ?? [];
                unset($this->remote[$p['id'] ?? 0]);
                $row = ['id' => $id, 'type' => 1, 'isPlanned' => true, 'amount' => number_format($p['amount'], 2, '.', ''),
                    'dateIso' => $p['date'], 'bankAccount' => ['id' => 8, 'currency' => 'RUR'], 'contractor' => ['id' => 13],
                    'importedId' => $p['importedId'], 'description' => $p['description'] ?? $old['description']];
                $this->remote[$id] = $row;
                if ($this->timeout) {
                    $this->timeout = false;
                    throw new ConnectionException('timeout');
                }

                return $ok(['transactions' => [$row]]);
            case '/v2/transactions/remove':
                unset($this->remote[$body['transactionsIds'][0]]);

                return $ok([]);
            default:
                throw new \LogicException("Unexpected URL $path");
        }
    }

    private function token(int $account = 777): string
    {
        $encode = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $data = $encode(json_encode(['alg' => 'HS256'])).'.'.$encode(json_encode([
            'iss' => 'https://demo.amocrm.ru', 'aud' => 'https://platform.example', 'client_uuid' => 'app-id',
            'account_id' => $account, 'user_id' => 93, 'jti' => (string) Str::uuid(), 'exp' => now()->timestamp + 1800,
            'iat' => now()->timestamp, 'nbf' => now()->timestamp,
        ]));

        return $data.'.'.$encode(hash_hmac('sha256', $data, 'test-secret', true));
    }

    private function card(string $action = 'show', array $input = [], int $lead = 41, int $status = 200): array
    {
        $revision = $this->setting->deals()->where('lead_id', $lead)->value('revision') ?? 0;
        $r = $this->postJson('/api/amocrm/adesk/card', $input + ['action' => $action, 'lead_id' => $lead, 'revision' => $revision],
            ['X-Auth-Token' => $this->token()]);
        $this->assertSame($status, $r->status(), mb_substr($r->content(), 0, 700));

        return $r->json();
    }

    private function create(int $count = 3, int $lead = 41): array
    {
        $plans = [];
        foreach (range(1, $count) as $i) {
            $plans[] = ['date' => "2026-12-1$i", 'amount' => 10000000];
        }
        $this->card('create', ['plans' => $plans, 'project_id' => 55] +
            ($this->newContractor ? ['create_contractor' => true] : ['contractor_id' => 13]), $lead);
        $this->drain();

        return $this->card(lead: $lead);
    }

    private function hook(int $id, string $type = 'transaction.confirmed', ?string $event = null): string
    {
        $event ??= (string) Str::uuid();
        $this->postJson(route('adesk.hook', [1, $this->setting->signature()]), [
            'eventId' => $event, 'eventType' => $type, 'data' => [['id' => $id, 'amount' => '999999999']],
        ])->assertOk();
        $this->drain();

        return $event;
    }

    private function drain(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $next = Sync::where('status', 'pending')->where('available_at', '<=', now())->oldest('id')->first();
            if (! $next) {
                break;
            }
            app()->call([new ProcessSync($next->id), 'handle']);
        }
        $this->assertSame([], Sync::where('status', 'failed')->get(['kind', 'detail'])->toArray());
    }

    public function test_three_payments_and_repeated_webhooks_update_fields_notes_and_actions(): void
    {
        $card = $this->create();
        $this->assertCount(3, $this->remote);
        $this->assertSame('Стройка', $card['project']);
        foreach ($this->writes as [$path, $body]) {
            $this->assertSame('/v2/transactions/create', $path);
            $this->assertSame(['income', 100000, 8, 2, 13, 55], array_map(fn ($key) => $body['transactions'][0][$key],
                ['type', 'amount', 'bankAccountId', 'categoryId', 'contractorId', 'projectId']));
        }
        $this->remote[100]['isPlanned'] = false;
        $event = $this->hook(100);
        $this->hook(100, event: $event);
        $this->hook(100);
        $this->assertSame(2, Sync::where('kind', 'webhook')->count());
        $card = $this->card();
        $this->assertSame(['budget' => 30000000, 'paid' => 10000000, 'balance' => 20000000, 'overdue' => 0, 'percent' => 33.33], $card['totals']);
        $this->assertSame('paid', $card['plans'][0]['status']);
        $patch = collect($this->crm)->pluck(1)->firstWhere('status_id', 61);
        $this->assertSame('100000.00', $patch['custom_fields_values'][0]['values'][0]['value']);
        $this->assertSame('200000.00', $patch['custom_fields_values'][1]['values'][0]['value']);
        $this->assertSame(1, collect($this->crm)->where(0, '/api/v4/tasks')->count());
        $this->assertSame(1, collect($this->crm)->where(0, '/api/v4/leads/41/notes')->count());

        foreach ([101, 102] as $id) {
            $this->remote[$id]['isPlanned'] = false;
            $this->hook($id);
        }
        $this->assertSame(0, $this->card()['totals']['balance']);
        $full = collect($this->crm)->pluck(1)->where('status_id', 62)->sole();
        $this->assertSame('Закрыт', $full['custom_fields_values'][4]['values'][0]['value']);
        $this->assertCount(3, $this->writes);
    }

    public function test_edit_rekeys_plan_and_external_change_and_confirmation_preserve_original_uuid(): void
    {
        $card = $this->create(1);
        $uuid = $card['plans'][0]['uuid'];
        $this->card('edit', ['uuid' => $uuid, 'date' => '2026-12-27', 'amount' => 12345678]);
        $this->drain();
        $this->assertSame(200, $this->setting->operations()->sole()->external_id);
        $this->assertSame('clever:'.$uuid, $this->remote[200]['importedId']);
        $this->assertSame('2026-12-27', $this->card()['plans'][0]['date']);
        $this->remote[300] = ['id' => 300, 'dateIso' => '2026.12.20', 'amount' => '120000.50'] + $this->remote[200];
        unset($this->remote[200]);
        $this->hook(300, 'transaction.updated');
        $this->assertSame('2026-12-20', $this->card()['plans'][0]['date']);
        $this->assertSame(12000050, $this->card()['plans'][0]['amount']);
        $this->noImported = true;
        $this->remote[301] = ['id' => 301, 'isPlanned' => false] + $this->remote[300];
        unset($this->remote[300]);
        $this->hook(300, 'transaction.deleted');
        $this->hook(301);
        $this->assertSame(301, $this->setting->operations()->sole()->external_id);
        $this->assertSame(12000050, $this->card()['totals']['paid']);
        $this->assertSame($uuid, $this->card()['plans'][0]['uuid']);
    }

    public function test_partial_payment_and_manual_match_between_two_deals_do_not_double_count(): void
    {
        $one = $this->create(1);
        $two = $this->create(1, 42);
        $this->remote[100]['amount'] = '30300.07';
        $this->remote[100]['isPlanned'] = false;
        $this->hook(100);
        $this->assertSame('partial', $this->card()['plans'][0]['status']);
        $this->remote[900] = ['id' => 900, 'importedId' => 'bank:900', 'amount' => '69699.93', 'description' => null] + $this->remote[100];
        $this->hook(900, 'transaction.created');
        $this->assertSame(3030007, $this->card()['totals']['paid']);
        $this->assertSame(0, $this->card(lead: 42)['totals']['paid']);
        $this->assertSame(900, $this->card()['unmatched'][0]['external_id']);
        $this->card('match', ['uuid' => $one['plans'][0]['uuid'], 'operation_id' => 900]);
        $this->drain();
        $this->card('match', ['uuid' => $two['plans'][0]['uuid'], 'operation_id' => 900], 42, 422);
        $this->hook(900);
        $this->assertCount(2, $this->card()['plans'][0]['receipts']);
        $this->assertSame(10000000, $this->card()['totals']['paid']);
        $this->assertSame('paid', $this->card()['plans'][0]['status']);
        $this->assertSame(0, $this->card(lead: 42)['totals']['paid']);
        $this->card('cancel', ['uuid' => $one['plans'][0]['uuid']], status: 422);
        $this->assertCount(2, $this->writes);
    }

    public function test_overdue_is_only_unpaid_balance_and_cancel_checks_live_status_first(): void
    {
        $c = $this->create();
        $this->remote[100]['isPlanned'] = false;
        $this->remote[100]['amount'] = '25000';
        $this->hook(100);
        $this->travel(11)->days();
        $this->artisan('adesk:dispatch')->assertSuccessful();
        $this->drain();
        $this->artisan('adesk:dispatch')->assertSuccessful();
        $this->drain();
        $this->assertSame(7500000, $this->card()['totals']['overdue']);
        $this->assertSame('overdue', $this->card()['plans'][0]['status']);
        $this->assertSame(1, collect($this->crm)->filter(fn ($r) => str_contains(data_get($r, '1.0.text', ''), 'Напомнить'))->count());
        $this->card('cancel', ['uuid' => $c['plans'][1]['uuid']]);
        $this->drain();
        $this->assertSame('cancelled', $this->card()['plans'][1]['status']);
        $this->assertSame([101], $this->writes[3][1]['transactionsIds']);
        $this->remote[102]['isPlanned'] = false;
        $this->card('cancel', ['uuid' => $c['plans'][2]['uuid']]);
        $this->drain();
        $this->assertSame('paid', $this->card()['plans'][2]['status']);
        $this->assertArrayHasKey(102, $this->remote);
        $this->assertCount(4, $this->writes);
    }

    public function test_interrupted_response_recovered_without_creating_a_second_plan_and_old_revision_rejected(): void
    {
        $this->timeout = true;
        $this->create(1);
        $this->assertSame('pending', Sync::where('kind', 'create')->sole()->status);
        $this->travel(2)->minutes();
        $this->drain();
        $this->assertSame('done', Sync::where('kind', 'create')->sole()->status);
        $this->assertSame(100, $this->setting->operations()->sole()->external_id);
        $this->card('create', ['revision' => 0, 'plans' => [['date' => '2026-12-11', 'amount' => 10000000]]], status: 409);
        $this->assertCount(1, $this->writes);
        $this->assertCount(1, $this->remote);
    }

    public function test_creates_requisites_separately_and_uses_encrypted_token_and_filtered_catalog(): void
    {
        $this->assertNotSame('secret-adesk', $this->setting->getRawOriginal('api_token'));
        $this->assertStringNotContainsString('secret-adesk', $this->setting->toJson());
        $this->assertSame($this->setting->catalog, Api::for($this->setting)->catalog());
        $this->newContractor = true;
        $this->assertSame([], $this->card('options')['contractors']);
        $this->create(1);
        $this->assertSame('/v1/contractor', $this->writes[0][0]);
        $this->assertSame('/v1/requisites', $this->writes[1][0]);
        $this->assertSame('0012345678', $this->writes[1][1]['inn']);
        $this->assertSame(13, $this->writes[2][1]['transactions'][0]['contractorId']);
    }

    public function test_account_pipeline_signature_and_nonce_guards(): void
    {
        $url = '/api/amocrm/adesk/card';
        $input = ['action' => 'show', 'lead_id' => 41, 'account_id' => 777];
        $token = $this->token();
        $this->postJson($url, $input, ['X-Auth-Token' => $token.'x'])->assertUnauthorized();
        $this->postJson($url, $input, ['X-Auth-Token' => $this->token(999)])->assertForbidden();
        $this->postJson($url, $input, ['X-Auth-Token' => $token])->assertOk();
        $this->postJson($url, $input, ['X-Auth-Token' => $token])->assertUnauthorized();
        $this->postJson(route('adesk.hook', [1, str_repeat('0', 64)]), [])->assertForbidden();
        $this->pipeline = 60;
        $this->card(status: 403);
        $this->assertSame(0, Sync::count());
        $this->assertSame([], $this->writes);
    }

    public function test_polling_catches_missed_receipt_and_uses_latest_budget_before_full_action(): void
    {
        $this->create(1);
        $this->price = 100000;
        $this->remote[100]['isPlanned'] = false;
        $this->travel(29)->minutes();
        $this->artisan('adesk:dispatch')->assertSuccessful();
        $this->drain();
        $this->assertSame(0, $this->card()['totals']['balance']);
        $this->assertCount(1, collect($this->crm)->pluck(1)->where('status_id', 62));
        $this->hook(100, 'transaction.deleted');
        $this->assertSame(10000000, $this->card()['totals']['paid']);
        unset($this->remote[100]);
        $this->hook(100, 'transaction.deleted');
        $this->assertSame(0, $this->card()['totals']['paid']);
        $this->assertSame(10000000, $this->card()['totals']['balance']);
    }

    public function test_definite_rate_limit_retries_but_lost_create_response_does_not_repeat_the_write(): void
    {
        $this->throttled = true;
        $this->create(1);
        $this->assertSame([], $this->remote);
        $this->travel(1)->minutes();
        $this->drain();
        $this->assertCount(1, $this->remote);
        $this->assertSame($this->writes[0][1], $this->writes[1][1]);
        $this->assertSame(2, Sync::where('kind', 'create')->sole()->attempts);
    }

    public function test_failed_requisites_do_not_create_the_contractor_twice(): void
    {
        $this->newContractor = $this->failRequisites = true;
        $this->card('create', ['plans' => [['date' => '2026-12-22', 'amount' => 10000000]], 'create_contractor' => true], status: 422);
        $this->create(1);
        $this->assertSame(1, collect($this->writes)->where(0, '/v1/contractor')->count());
        $this->assertSame(2, collect($this->writes)->where(0, '/v1/requisites')->count());
    }

    public function test_delayed_unsent_plan_can_be_rescheduled_without_creating_an_actual_receipt(): void
    {
        $this->card('create', ['contractor_id' => 13, 'plans' => [['amount' => 12000, 'date' => '2026-12-02']]]);
        $this->travel(1)->days();
        $sync = Sync::where('kind', 'create')->sole();
        app()->call([new ProcessSync($sync->id), 'handle']);
        $this->assertSame('failed', $sync->refresh()->status);
        $this->assertSame([], $this->writes);
        $plan = $this->card()['plans'][0];
        $this->assertTrue($plan['unsent']);
        $this->card('edit', ['uuid' => $plan['uuid'], 'amount' => 20000, 'date' => '2026-12-03']);
        $this->drain();
        $this->assertSame('2026-12-03', $this->remote[100]['dateIso']);
        $this->assertSame(0, $this->card()['totals']['paid']);
    }

    public function test_unrelated_receipts_expenses_and_foreign_references_do_not_credit_the_lead(): void
    {
        $this->create(1);
        foreach ([['type' => 2], ['bankAccount' => ['id' => 99]], ['contractor' => ['id' => 43]], ['isTransfer' => true],
            ['importedId' => 'clever:'.Str::uuid()]] as $i => $patch) {
            $id = 600 + $i;
            $this->remote[$id] = $patch + ['id' => $id, 'isPlanned' => false, 'importedId' => 'bank:'.$id] + $this->remote[100];
            $this->hook($id, 'transaction.created');
        }
        $this->assertSame(1, $this->setting->operations()->count());
        $this->assertSame(0, $this->card()['totals']['paid']);
        $this->assertSame([], $this->card()['unmatched']);
        $this->card('create', ['plans' => [['date' => '2026-12-04', 'amount' => 20000001]]], status: 422);
        $this->card('create', ['plans' => [['date' => '2026-12-01', 'amount' => 10]]], status: 422);
        $this->assertCount(1, $this->writes);
    }

    public function test_matching_is_scoped_even_with_same_external_ids_for_two_accounts(): void
    {
        $this->create(1);
        DB::statement("INSERT INTO users VALUES (2,1,0,'amocrm','Other','other@example.com')");
        $other = Setting::create(['user_id' => 2]);
        $foreignDeal = $other->deals()->create(['lead_id' => 41, 'budget' => 100, 'contractor_name' => 'Other', 'contractor_id' => 13]);
        $foreignPlan = $foreignDeal->plans()->create(['uuid' => (string) Str::uuid(), 'amount' => 100, 'bank_id' => 8, 'category_id' => 2, 'due_date' => '2026-12-20']);
        $other->operations()->create(['external_id' => 100, 'imported_id' => $foreignPlan->importedId(), 'amount' => 100,
            'planned' => true, 'date' => '2026-12-20', 'bank_id' => 8, 'plan_id' => $foreignPlan->id]);
        $this->card('cancel', ['uuid' => $foreignPlan->uuid], status: 422);
        $this->remote[100]['isPlanned'] = false;
        $this->hook(100);
        $this->assertSame(10000000, $this->card()['totals']['paid']);
        $this->assertSame(0, $foreignDeal->refresh()->paid);
        $this->assertTrue($other->operations()->sole()->planned);
    }

    public function test_only_explicit_manual_adjustment_reduces_an_open_forecast_and_never_writes_the_receipts(): void
    {
        $uuid = $this->create(1)['plans'][0]['uuid'];
        $this->remote[900] = ['id' => 900, 'amount' => '40000', 'isPlanned' => false, 'importedId' => 'bank:900', 'description' => null] + $this->remote[100];
        $this->remote[901] = ['id' => 901, 'amount' => '60000', 'importedId' => 'bank:901'] + $this->remote[900];
        $this->card('match', ['uuid' => $uuid, 'operation_id' => 900, 'adjust_plan' => true]);
        $this->drain();
        $this->assertSame('60000.00', $this->remote[200]['amount']);
        $this->assertTrue($this->remote[200]['isPlanned']);
        $this->assertSame(10000000, $this->card()['plans'][0]['amount']);
        $this->assertSame(4000000, $this->card()['totals']['paid']);
        $this->card('match', ['uuid' => $uuid, 'operation_id' => 901, 'adjust_plan' => true]);
        $this->drain();
        $this->assertSame([900, 901], array_keys($this->remote));
        $this->assertSame('paid', $this->card()['plans'][0]['status']);
        $this->assertSame(10000000, $this->card()['totals']['paid']);
        $this->assertSame([200], $this->writes[2][1]['transactionsIds']);
        $this->assertCount(3, $this->writes);
    }

    public function test_preview_rechecks_owner_permissions_on_install_payment_actions_and_existing_settings(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs(User::findOrFail(1));
        $this->post(route('integrations.connect', ['widget' => 'adesk']))
            ->assertRedirect(AdeskResource::getUrl('edit', ['record' => 1]));
        $url = \App\Services\Payments\Adesk\Installation::url($this->setting);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->amoAdmin = false;
        $this->card(status: 403);
        $this->amoAdmin = true;
        DB::table('users')->where('id', 1)->update(['is_root' => false]);
        $this->actingAs(User::findOrFail(1));
        $this->assertFalse($this->setting->refresh()->available());
        $this->assertNull(app(\App\Services\Integrations\IntegrationProvisioningService::class)
            ->provisionAppForUser(auth()->user(), 'adesk'));
        $this->assertNull(app(\App\Services\Billing\WidgetSubscriptionAccessService::class)->ensureTrialForWidget(1, 'adesk'));
        Livewire::test(EditAdesk::class, ['record' => 1])->assertForbidden();
        Livewire::test(SyncHistory::class, ['record' => 1])->assertForbidden();
        $this->get(route('integrations.open', ['app' => 1]))->assertForbidden();
        $this->post(route('integrations.connect', ['widget' => 'adesk']))->assertForbidden();
        $this->card(status: 403);
        $this->postJson(route('adesk.hook', [1, $this->setting->signature()]), [])->assertForbidden();
        foreach (['', 'untrusted', $params['state']] as $state) {
            $this->postJson('/api/amocrm/install/adesk', ['referer' => 'demo.amocrm.ru', 'code' => 'temporary', 'state' => $state])
                ->assertUnprocessable();
        }
        Queue::assertNotPushed(\App\Jobs\Integrations\CompleteAmoCrmWidgetInstallation::class);
        $this->assertDatabaseCount('payment_connections', 1);
        $this->assertSame(0, Sync::count());
    }

    public function test_install_and_signed_disconnect_only_affect_this_widget(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->mock(\App\Services\Integrations\AmoCrmWidgetLifecycleTelegramNotifier::class)
            ->shouldReceive('notify')->once();
        $this->actingAs(User::findOrFail(1));
        $url = \App\Services\Payments\Adesk\Installation::url($this->setting);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->postJson('/api/amocrm/install/adesk', ['referer' => 'demo.amocrm.ru', 'code' => 'temporary', 'state' => $params['state']])
            ->assertStatus(202);
        Queue::assertPushed(\App\Jobs\Integrations\CompleteAmoCrmWidgetInstallation::class, fn ($job) => $job->widget === 'adesk' && $job->platformUserId === 1 && $job->encryptedAuthorizationCode !== 'temporary');
        DB::table('accounts')->insert(['id' => 2, 'user_id' => 1, 'amo_account_id' => 777, 'active' => true, 'widget' => 'default', 'client_id' => 'shared']);
        $payload = ['client_uuid' => 'app-id', 'account_id' => 777];
        $this->postJson('/api/amocrm/off/adesk', $payload)->assertForbidden();
        $this->postJson('/api/amocrm/off/adesk', $payload + ['signature' => hash_hmac('sha256', 'app-id|777', 'test-secret')])
            ->assertOk()->assertJsonPath('updated', 1);
        $this->assertFalse($this->setting->refresh()->enabled);
        $this->assertSame(1, DB::table('accounts')->where('id', 2)->value('active'));
        $this->card(status: 403);
    }

    public function test_admin_can_open_a_new_disabled_connection_without_credentials(): void
    {
        $this->createCrmFields();
        Filament::setCurrentPanel(Filament::getPanel('app'));
        config(['services.amocrm.widgets.adesk.client_id' => null, 'services.amocrm.widgets.adesk.client_secret' => null]);
        DB::statement("INSERT INTO users VALUES (2,1,1,'amocrm','Admin','admin@example.com')");
        $this->actingAs(User::findOrFail(2));
        $response = $this->post(route('integrations.connect', ['widget' => 'adesk']));
        $setting = Setting::where('user_id', 2)->sole();
        $url = AdeskResource::getUrl('edit', ['record' => $setting]);
        $response->assertRedirect($url);
        $this->get(route('integrations.open', ['app' => $setting->app->id]))->assertRedirect($url);
        $this->post(route('integrations.connect', ['widget' => 'adesk']))->assertRedirect($url);
        $this->assertFalse($setting->enabled);
        $this->assertFalse($setting->active);
        $this->assertNull($setting->account_id);
        $this->assertSame(1, Setting::where('user_id', 2)->count());
        Livewire::test(EditAdesk::class, ['record' => $setting->id])->assertSuccessful()
            ->assertSee('Платежи по сделкам')->assertActionDisabled('account')->assertActionEnabled('archive');
        Http::assertNothingSent();
    }

    private function createCrmFields(): void
    {
        DB::statement('CREATE TABLE amocrm_fields (field_id INTEGER, entity_type TEXT, type TEXT, name TEXT, user_id INTEGER, active BOOLEAN)');
        DB::statement('CREATE TABLE amocrm_statuses (id INTEGER PRIMARY KEY, status_id INTEGER, pipeline_id INTEGER, name TEXT,
            pipeline_name TEXT, user_id INTEGER, active BOOLEAN, is_archive BOOLEAN)');
        DB::statement("INSERT INTO amocrm_statuses VALUES (1,61,5,'Старт','Воронка',1,1,0), (2,62,5,'Финиш','Воронка',1,1,0)");
        foreach ([12, 23, 24, 25, 26, 27] as $id) {
            DB::table('amocrm_fields')->insert(['field_id' => $id, 'entity_type' => 'leads', 'type' => 'text', 'name' => "Поле $id", 'user_id' => 1, 'active' => true]);
        }
    }

    public function test_filament_settings_and_log_are_scoped_and_never_send_token(): void
    {
        $this->createCrmFields();
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs(User::findOrFail(1));
        Livewire::test(EditAdesk::class, ['record' => 1])->assertSuccessful()->assertSee('Просрочка')
            ->assertDontSee('secret-adesk')->call('save')->assertHasNoErrors()
            ->callAction('archive')->assertFileDownloaded('widget.zip');
        $this->assertSame('secret-adesk', $this->setting->refresh()->api_token);
        $this->create(1);
        Livewire::test(SyncHistory::class, ['record' => 1])->assertSuccessful()->assertSee('Создание плана')->assertDontSee('secret-adesk');
        $this->actingAs((new User)->forceFill(['id' => 2, 'active' => true, 'is_root' => true]));
        Livewire::test(EditAdesk::class, ['record' => 1])->assertNotFound();
        Livewire::test(SyncHistory::class, ['record' => 1])->assertForbidden();
    }
}
