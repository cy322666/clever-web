<?php

namespace Tests\Unit\Workflows;

use App\Models\User;
use App\Services\Workflows\WorkflowBrowserDocument;
use App\Services\Workflows\WorkflowDefinitionValidator;
use App\Services\Workflows\WorkflowHttpBody;
use App\Services\Workflows\WorkflowTransfer;
use App\Workflows\Actions\WorkflowHttpRequestAction;
use App\Workflows\Context\WorkflowContext;
use App\Workflows\Engine\WorkflowDebugger;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\WorkflowBrowserDatabase;
use Tests\Support\WorkflowCanvasDatabase;
use Tests\Support\WorkflowCanvasFixture;
use Tests\TestCase;

class WorkflowHttpMultipartTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function action(string $address = '93.184.216.34'): WorkflowHttpRequestAction
    {
        return new class($address) extends WorkflowHttpRequestAction {
            public function __construct(private string $address) {}
            protected function addresses(string $host): array { return [$this->address]; }
        };
    }

    private function config(array $extra = []): array
    {
        return $extra + [
            'url' => 'https://multipart.example/upload', 'method' => 'POST', 'body_format' => 'multipart',
            'multipart_fields' => [
                ['name' => 'comment', 'type' => 'text', 'value' => 'Заявка {{ $json.id }}'],
                ['name' => 'file', 'type' => 'file', 'filename' => 'отчёт-{{ $json.id }}.csv',
                    'content_type' => 'text/csv', 'value' => "ID,Name\r\n".'{{ $json.id }},{{ $json.name }}'."\r\n"],
            ],
        ];
    }

    public function test_wire_format_keeps_order_repeated_keys_utf8_newlines_and_empty_parts(): void
    {
        $options = [];
        Http::fake(function ($request, $sent) use (&$options) {
            $options = $sent;
            return Http::response(['accepted' => true], 202);
        });
        $config = $this->config([
            'headers' => ['cOnTeNt-TyPe' => 'application/json', 'X-Keep' => 'yes'],
            'body' => '{{ broken', 'form_fields' => [['name' => 'old', 'value' => '{{ $node["Missing"].id }}']],
        ]);
        $config['multipart_fields'][] = ['name' => 'comment', 'type' => 'text', 'value' => null];
        $config['multipart_fields'][] = ['name' => 'file', 'type' => 'file', 'filename' => 'notes.txt',
            'content_type' => 'text/plain; charset=UTF-8', 'value' => "  {{ \$json.name }}\n"];
        $context = (new WorkflowContext)->setStepOutput('source', ['id' => 17, 'name' => 'Иван & +%']);
        $result = $this->action()->handle($config, $context);
        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame(202, $result['output']['status']);
        Http::assertSentCount(1);
        $request = Http::recorded()[0][0];
        $this->assertTrue($request->hasHeader('X-Keep', 'yes'));
        $this->assertCount(1, $request->header('Content-Type'));
        $this->assertSame(1, preg_match('~^multipart/form-data; boundary=([^\s;]+)$~', $request->header('Content-Type')[0], $match));
        $chunks = explode('--'.$match[1], $request->body());
        $this->assertCount(6, $chunks);
        $this->assertSame("--\r\n", $chunks[5]);
        $expected = [
            ['comment', null, null, 'Заявка 17'],
            ['file', 'отчёт-17.csv', 'text/csv', "ID,Name\r\n17,Иван & +%\r\n"],
            ['comment', null, null, ''],
            ['file', 'notes.txt', 'text/plain; charset=UTF-8', "  Иван & +%\n"],
        ];
        foreach ($expected as $index => [$name, $filename, $mime, $text]) {
            [$headers, $content] = explode("\r\n\r\n", $chunks[$index + 1], 2);
            $this->assertStringContainsString('Content-Disposition: form-data; name="'.$name.'"', $headers);
            if ($filename === null) {
                $this->assertStringNotContainsString('filename=', $headers);
            } else {
                $this->assertStringContainsString('filename="'.$filename.'"', $headers);
                $this->assertStringContainsString('Content-Type: '.$mime, $headers);
            }
            $this->assertSame($text."\r\n", $content);
        }
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['multipart.example:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
    }

    public function test_multipart_guards_include_the_encoded_size_and_check_metadata_after_interpolation(): void
    {
        Http::fake();
        $file = $this->config()['multipart_fields'][1];
        foreach (['bad', [], [null], [['type' => 'url']], [['type' => 'text', 'name' => '']],
            [['name' => "evil\r\nHeader: 1"] + $file], [['filename' => '../report.txt'] + $file],
            [['filename' => ''] + $file], [['content_type' => "text/csv\r\nX: abc"] + $file],
            [['content_type' => 'invalid'] + $file], [['value' => ['nested']] + $file],
            [['value' => "\xFF"] + $file], [['value' => str_repeat('x', WorkflowHttpBody::MAX_BYTES - 1)] + $file],
        ] as $fields) {
            $config = $this->config(['multipart_fields' => $fields]);
            $this->assertNotEmpty(WorkflowDefinitionValidator::configIssues('http_request', $config));
            $this->assertFalse($this->action()->handle($config)['success']);
        }
        foreach ([['id' => "1\"\nX: 1"], ['id' => 1, 'name' => str_repeat('я', 524288)]] as $data) {
            $context = (new WorkflowContext)->setStepOutput('source', $data);
            $this->assertFalse($this->action()->handle($this->config(), $context)['success']);
        }
        $this->assertFalse($this->action('127.0.0.1')->handle($this->config(), new WorkflowContext)['success']);
        $this->assertFalse($this->action()->handle($this->config(['timeout' => 31]), new WorkflowContext)['success']);
        Http::assertNothingSent();
    }

    public function test_test_modes_do_not_send_and_inactive_bodies_are_ignored(): void
    {
        Http::fake(fn () => Http::response('ok'));
        $context = new WorkflowContext;
        $config = $this->config(['multipart_fields' => [['type' => 'text', 'name' => 'id', 'value' => '42', 'filename' => '{{ bad']],
            'body' => '{{ missing', 'form_fields' => [['name' => '{{ bad']]]);
        $definition = ['trigger' => ['type' => 'manual'], 'actions' => [['id' => 'http', 'type' => 'http_request', 'config' => $config]]];
        $this->assertSame([], WorkflowDefinitionValidator::issues($definition));
        foreach ([(new WorkflowContext)->setTriggerSource('test'), (new WorkflowContext)->setVariable('_dry_run', true),
            (new WorkflowContext)->setVariable('_test_mode', true)] as $dry) {
            $this->assertTrue($this->action()->handle($config, $dry)['output']['dry_run']);
        }
        Http::assertNothingSent();
        foreach (['GET', 'HEAD'] as $method) {
            $this->assertTrue($this->action()->handle(['method' => $method] + $config, $context)['success']);
        }
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('', $request->body());
            $this->assertFalse($request->hasHeader('Content-Type'));
        }
        $old = ['url' => $config['url'], 'method' => 'POST', 'multipart_fields' => [['type' => 'file', 'value' => '{{ bad']]];
        foreach ([['body' => '{"id":1}'], ['body_format' => 'form', 'form_fields' => [['name' => 'id', 'value' => 2]]]] as $settings) {
            $definition['actions'][0]['config'] = $old + $settings;
            $this->assertSame([], WorkflowDefinitionValidator::issues($definition));
            $this->assertTrue($this->action()->handle($old + $settings, $context)['success']);
        }
        $this->assertSame('{"id":1}', Http::recorded()[2][0]->body());
        $this->assertSame('id=2', Http::recorded()[3][0]->body());
    }

    public function test_example_import_editor_save_reopen_and_export_keep_templates_and_strip_headers(): void
    {
        WorkflowBrowserDatabase::prepare();
        $this->actingAs(User::findOrFail(1));
        $flow = WorkflowTransfer::import(file_get_contents(base_path('../docs/workflows-http-multipart.json')))->fresh();
        $this->assertFalse($flow->is_active);
        $this->assertSame([], WorkflowDefinitionValidator::issues($flow->definition));
        $service = app(WorkflowBrowserDocument::class);
        $document = $service->document($flow);
        $config = &$document['definition']['actions'][1]['config'];
        $config['headers'] = '{"Authorization":"test-only"}';
        $config['multipart_fields'][1]['value'] = "  \r\n".$config['multipart_fields'][1]['value']."\n ";
        $this->putJson('/workflow-editor/'.$flow->id.'/document', ['version' => $service->version($flow), 'document' => $document])->assertOk();
        $saved = $flow->fresh();
        $reopened = $service->document($saved)['definition']['actions'][1]['config'];
        $this->assertSame('multipart', $reopened['body_format']);
        $this->assertSame($config['multipart_fields'], $reopened['multipart_fields']);
        $json = WorkflowTransfer::encode($saved->name, $saved->definition);
        $this->assertStringNotContainsString('test-only', $json);
        $imported = WorkflowTransfer::import($json)->fresh();
        $this->assertSame($config['multipart_fields'], $imported->definition['actions'][1]['config']['multipart_fields']);
        Http::assertNothingSent();
    }

    public function test_editing_and_switching_body_formats_preserves_the_other_settings(): void
    {
        WorkflowCanvasDatabase::prepare();
        $initial = ['method' => 'POST', 'url' => 'https://example.invalid', 'body' => '{"key":1}',
            'form_fields' => [['name' => 'id', 'value' => '17']]];
        $fields = $this->config()['multipart_fields'];
        $page = Livewire::test(WorkflowCanvasFixture::class, ['workflowActions' => [
            ['id' => 'http', 'type' => 'http_request', 'config' => $initial],
        ]])->call('openWorkflowActionEditor', 'http')
            ->set('mountedActions.0.data.body_format', 'multipart')
            ->set('mountedActions.0.data.multipart_fields', $fields)
            ->call('callMountedAction')->assertHasNoErrors()
            ->call('openWorkflowActionEditor', 'http')->assertSet('mountedActions.0.data.body_format', 'multipart')
            ->set('mountedActions.0.data.body_format', 'form')
            ->call('callMountedAction')->assertHasNoErrors();

        $saved = $page->get('workflowActions')[0]['config'];
        $this->assertSame($initial['body'], $saved['body']);
        $this->assertSame($initial['form_fields'], array_values($saved['form_fields']));
        $parts = array_values($saved['multipart_fields']);
        $this->assertSame($fields[0]['value'], $parts[0]['value']);
        $this->assertEquals($fields[1], $parts[1]);
        Http::assertNothingSent();
    }

    public function test_example_runs_from_the_manual_trigger_and_does_not_reinterpret_file_data(): void
    {
        WorkflowBrowserDatabase::prepare();
        Http::fake(fn () => Http::response(['accepted' => true]));
        $this->app->instance(WorkflowHttpRequestAction::class, $this->action());
        $runner = app(WorkflowDebugger::class);
        $definition = WorkflowTransfer::decode(file_get_contents(base_path('../docs/workflows-http-multipart.json')))['definition'];
        $session = $runner->start($definition, [], null, 1, true);
        $session = $runner->advance($runner->advance($session));
        $this->assertSame('completed', $session['status'], $session['error'] ?? '');
        Http::assertSentCount(1);
        $body = Http::recorded()[0][0]->body();
        $this->assertStringContainsString('Конверсия 1234567890', $body);
        $this->assertStringContainsString("ClientId,Target,DateTime\n1234567890,qualified,1700000000\n\r\n", $body);

        $step = ['id' => 'upload', 'type' => 'http_request', 'config' => $this->config()];
        $session = $runner->executeNode($step, [], ['name' => '{{ $json.id }}', 'id' => 42], null, 1, true);
        $this->assertSame('completed', $session['status'], $session['error'] ?? '');
        $this->assertStringContainsString('42,{{ $json.id }}', Http::recorded()[1][0]->body());
    }
}
